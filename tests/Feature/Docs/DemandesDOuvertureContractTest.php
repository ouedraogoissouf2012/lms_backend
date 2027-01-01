<?php

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Models\SchoolRegistrationRequest;
use App\Services\SchoolRegistration\DemandesDOuvertureListees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\TraiteUneDemandeDOuverture;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\Support\OpenApi\OpenApiSchemaValidator;
use Tests\TestCase;

/**
 * Contrat de `GET /admin/school-requests` et de la réponse de `POST …/validate` (#1882) : chaque réponse RÉELLE
 * suit `docs/openapi.yaml`, et une ligne de la liste ne montre RIEN d'autre que ses champs décrits.
 *
 * - sans `statut` : la file en attente, comme avant #1882 ;
 * - `statut=validee` / `refusee` : la décision, sa date et l'état de l'envoi du lien (`activation_envoi`) ;
 * - le jeton est chargé avec la page : le nombre de lectures de `activation_tokens` ne suit pas le nombre de lignes.
 *
 * Vrai jeton (`asTenant`) pour le supradmin ; horloge figée.
 */
final class DemandesDOuvertureContractTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;
    use TraiteUneDemandeDOuverture;
    use ValidatesAgainstOpenApi;

    private const LISTE = '/admin/school-requests';

    private const VALIDATION = '/admin/school-requests/{schoolRequest}/validate';

    private const CLES_D_UNE_LIGNE = [
        'id', 'nom_demandeur', 'email_demandeur', 'telephone_demandeur', 'nom_ecole', 'type_etablissement',
        'type_etablissement_precision', 'slug_souhaite', 'usage_prevu', 'created_at', 'statut', 'decide_le', 'motif_refus',
        'activation_envoi',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 09:00:00');
        Queue::fake();
        $this->brancherLeCanal();
    }

    public function test_sans_statut_la_file_en_attente_seule_comme_avant(): void
    {
        $enAttente = SchoolRegistrationRequest::factory()->create();
        $this->valider(SchoolRegistrationRequest::factory()->create())->assertOk();

        $reponse = $this->lister()->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $enAttente->id)
            ->assertJsonPath('data.0.statut', 'en_attente')
            ->assertJsonPath('data.0.activation_envoi', ['etat' => null, 'le' => null]);

        $this->assertMatchesOpenApiResponse($reponse, self::LISTE, 'get');
        self::assertSame(self::CLES_D_UNE_LIGNE, array_keys($this->premiereLigne($reponse)));
    }

    public function test_les_demandes_validees_portent_l_etat_de_l_envoi_de_leur_lien(): void
    {
        $demande = SchoolRegistrationRequest::factory()->create();
        $this->valider($demande)->assertOk();

        $reponse = $this->lister('validee')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $demande->id)
            ->assertJsonPath('data.0.decide_le', now()->toJSON())
            ->assertJsonPath('data.0.activation_envoi', ['etat' => 'en_file', 'le' => now()->toIso8601String()]);

        $this->assertMatchesOpenApiResponse($reponse, self::LISTE, 'get');
        self::assertSame(self::CLES_D_UNE_LIGNE, array_keys($this->premiereLigne($reponse)), 'Ni institution_id, ni activation_token_id.');
        $this->laSpecRefuseUneLigneAvec($reponse, 'activation_token_id');
    }

    public function test_les_demandes_refusees_portent_leur_motif_et_aucun_envoi(): void
    {
        $demande = SchoolRegistrationRequest::factory()->create();
        $motif = 'Le dossier ne décrit aucun établissement réel.';
        $this->asTenant($this->supradmin())->postJson("/api/admin/school-requests/{$demande->id}/refuse", ['motif_refus' => $motif])->assertOk();

        $reponse = $this->lister('refusee')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.motif_refus', $motif)
            ->assertJsonPath('data.0.activation_envoi', ['etat' => null, 'le' => null]);

        $this->assertMatchesOpenApiResponse($reponse, self::LISTE, 'get');
    }

    public function test_un_statut_inconnu_est_refuse(): void
    {
        $reponse = $this->lister('archivee')->assertUnprocessable()->assertJsonValidationErrors(['statut']);

        $this->assertMatchesOpenApiResponse($reponse, self::LISTE, 'get');
    }

    public function test_la_reponse_de_validation_suit_la_spec(): void
    {
        $reponse = $this->valider(SchoolRegistrationRequest::factory()->create())->assertOk();

        $this->assertMatchesOpenApiResponse($reponse, self::VALIDATION, 'post');
        self::assertSame(['etat' => 'en_file', 'le' => now()->toIso8601String()], $reponse->json('data.activation_envoi'));
    }

    public function test_le_jeton_est_lu_une_fois_par_page_jamais_une_fois_par_ligne(): void
    {
        $this->valider(SchoolRegistrationRequest::factory()->create())->assertOk();
        $uneLigne = $this->lecturesDesJetons();

        for ($i = 0; $i < 3; $i++) {
            $this->valider(SchoolRegistrationRequest::factory()->create())->assertOk();
        }
        $quatreLignes = $this->lecturesDesJetons();

        self::assertSame(1, $uneLigne, 'Une lecture des jetons pour la page.');
        self::assertSame($uneLigne, $quatreLignes, 'Le nombre de lectures ne suit pas le nombre de lignes (N+1).');
    }

    /** @return TestResponse<Response> */
    private function lister(?string $statut = null): TestResponse
    {
        return $this->asTenant($this->supradmin())->getJson('/api'.self::LISTE.($statut === null ? '' : "?statut={$statut}"));
    }

    /**
     * @param  TestResponse<Response>  $reponse
     * @return array<string, mixed>
     */
    private function premiereLigne(TestResponse $reponse): array
    {
        $ligne = $reponse->json('data.0');
        self::assertIsArray($ligne);

        return $ligne;
    }

    /** Les SELECT de la liste `validee` qui lisent `activation_tokens`. */
    private function lecturesDesJetons(): int
    {
        $supradmin = $this->supradmin();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->asTenant($supradmin)->getJson('/api'.self::LISTE.'?statut=validee')->assertOk();
        $requetes = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($requetes, static fn (array $requete): bool => str_contains(
            str_replace(['"', '`'], '', (string) $requete['query']),
            'from activation_tokens',
        )));
    }

    /**
     * La spec MORD sur une ligne : la même réponse, augmentée d'un champ non décrit, est refusée. Sans cette
     * preuve, un `additionalProperties` oublié laisserait fuir une colonne en silence.
     *
     * @param  TestResponse<Response>  $reponse
     */
    private function laSpecRefuseUneLigneAvec(TestResponse $reponse, string $cle): void
    {
        $spec = OpenApiSchemaValidator::depuisFichier(base_path('docs/openapi.yaml'));
        $schema = $spec->schemaDeReponse(self::LISTE, 'get', 200);
        self::assertNotNull($schema);
        $corps = json_decode((string) $reponse->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $corps);
        self::assertSame([], $spec->erreurs($corps, $schema), 'Témoin : la réponse réelle passe.');

        $lignes = $corps->data ?? null;
        self::assertIsArray($lignes);
        $premiere = $lignes[0] ?? null;
        self::assertInstanceOf(stdClass::class, $premiere);
        $premiere->{$cle} = 1;

        self::assertNotSame([], $spec->erreurs($corps, $schema), "La spec admet une ligne avec « {$cle} ».");
        self::assertNotContains($cle, DemandesDOuvertureListees::CHAMPS);
    }
}
