<?php

declare(strict_types=1);

namespace Tests\Feature\SchoolRegistration;

use App\Enums\TypeEtablissement;
use App\Models\Institution;
use App\Models\SchoolRegistrationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1976 (frontend_lms#865 E01) — la demande d'ouverture déclare le type de l'établissement.
 *
 * Troisième temps (E01, étape 3) : le type est EXIGÉ. Le front qui l'envoie, et l'exige déjà à l'écran, est en
 * production (frontend_lms#967, squash 91b3cb59). Une nouvelle demande sans type reçoit une 422 en français ; une
 * demande antérieure, déposée en mode tolérant, garde son type nul et se lit `null` (« non renseigné » à l'écran).
 *
 * Le supradmin lit le type avec un vrai jeton, et chaque ligne lue suit la spec ; le superAdmin de deux écoles
 * existantes, avec le sien, ne lit rien : la file des demandes n'appartient à aucune école.
 */
final class LeTypeDEtablissementTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const DEPOT = '/api/school-requests';

    private const LISTE = '/api/admin/school-requests';

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('');
    }

    public function test_chaque_demande_garde_son_type_et_le_supradmin_le_lit(): void
    {
        $this->deposer('lycee@exemple.ci', ['type_etablissement' => 'lycee_ou_college'])->assertCreated();
        $this->deposer('autre@exemple.ci', [
            'type_etablissement' => 'autre',
            'type_etablissement_precision' => 'Institut de formation des enseignants',
        ])->assertCreated();

        $lignes = $this->lignesLuesParLeSupradmin();

        self::assertSame(['lycee_ou_college', null], self::typeDe($lignes['lycee@exemple.ci']));
        self::assertSame(['autre', 'Institut de formation des enseignants'], self::typeDe($lignes['autre@exemple.ci']));
        $enBase = SchoolRegistrationRequest::query()->where('email_demandeur', 'lycee@exemple.ci')->sole();
        self::assertSame(TypeEtablissement::LyceeOuCollege, $enBase->type_etablissement);
    }

    public function test_le_superadmin_de_deux_ecoles_ne_lit_pas_les_demandes(): void
    {
        $this->deposer('lycee@exemple.ci', ['type_etablissement' => 'lycee_ou_college'])->assertCreated();

        foreach ([Institution::factory()->create(), Institution::factory()->create()] as $ecole) {
            $admin = User::factory()->create(['institution_id' => $ecole->getKey(), 'role' => 'superAdmin']);

            $reponse = $this->asTenant($admin)->getJson(self::LISTE)->assertForbidden();
            self::assertStringNotContainsString('lycee_ou_college', (string) $reponse->getContent());
        }
    }

    public function test_sans_type_la_demande_est_refusee(): void
    {
        foreach (['sans-type@exemple.ci' => [], 'type-nul@exemple.ci' => ['type_etablissement' => null], 'type-vide@exemple.ci' => ['type_etablissement' => '']] as $email => $surcharge) {
            $this->deposer($email, $surcharge)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['type_etablissement' => 'Choisissez le type de votre établissement.']);
        }

        $this->assertDatabaseCount('school_registration_requests', 0);
    }

    public function test_une_demande_anterieure_sans_type_se_lit_non_renseignee(): void
    {
        SchoolRegistrationRequest::factory()->create(['email_demandeur' => 'anterieure@exemple.ci']);
        $this->deposer('lycee@exemple.ci', ['type_etablissement' => 'lycee_ou_college'])->assertCreated();

        $lignes = $this->lignesLuesParLeSupradmin();

        self::assertArrayHasKey('type_etablissement', $lignes['anterieure@exemple.ci']);
        self::assertSame([null, null], self::typeDe($lignes['anterieure@exemple.ci']));
        self::assertSame(['lycee_ou_college', null], self::typeDe($lignes['lycee@exemple.ci']));
    }

    public function test_un_second_depot_ne_change_pas_le_type_et_le_signale(): void
    {
        // Avant le PREMIER dépôt : le contrôleur, et le journal de son service, sont mémoïsés sur la route.
        Log::spy();
        $this->deposer('lycee@exemple.ci', ['type_etablissement' => 'lycee_ou_college'])->assertCreated();

        $this->deposer('lycee@exemple.ci', ['type_etablissement' => 'superieur_prive'])->assertCreated();

        self::assertSame(TypeEtablissement::LyceeOuCollege, SchoolRegistrationRequest::query()->sole()->type_etablissement);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $contexte): bool => in_array('type_etablissement', $contexte['champs'], true),
        );
    }

    public function test_un_type_hors_liste_est_refuse(): void
    {
        $this->deposer('hors@exemple.ci', ['type_etablissement' => 'ecole_primaire'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type_etablissement' => 'Choisissez le type de votre établissement dans la liste.']);

        $this->assertDatabaseCount('school_registration_requests', 0);
    }

    public function test_autre_exige_sa_precision(): void
    {
        $this->deposer('autre@exemple.ci', ['type_etablissement' => 'autre'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type_etablissement_precision' => 'Précisez le type de votre établissement.']);

        $this->assertDatabaseCount('school_registration_requests', 0);
    }

    public function test_une_precision_sans_autre_est_refusee(): void
    {
        $this->deposer('lycee@exemple.ci', ['type_etablissement' => 'lycee_ou_college', 'type_etablissement_precision' => 'Collège'])
            ->assertUnprocessable()->assertJsonValidationErrors(['type_etablissement_precision']);
        $this->deposer('sans@exemple.ci', ['type_etablissement_precision' => 'Collège'])
            ->assertUnprocessable()->assertJsonValidationErrors(['type_etablissement_precision']);

        $this->assertDatabaseCount('school_registration_requests', 0);
    }

    public function test_la_precision_tient_en_191_caracteres(): void
    {
        $this->deposer('long@exemple.ci', ['type_etablissement' => 'autre', 'type_etablissement_precision' => str_repeat('é', 192)])
            ->assertUnprocessable()->assertJsonValidationErrors(['type_etablissement_precision']);
        $this->deposer('juste@exemple.ci', ['type_etablissement' => 'autre', 'type_etablissement_precision' => str_repeat('é', 191)])
            ->assertCreated();
    }

    public function test_la_spec_decrit_la_liste_exacte_et_l_exige(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $entree = $spec['components']['schemas']['SchoolRegistrationRequestInput'];

        self::assertSame(array_column(TypeEtablissement::cases(), 'value'), $entree['properties']['type_etablissement']['enum']);
        self::assertFalse($entree['properties']['type_etablissement']['nullable'] ?? false);
        self::assertSame(191, $entree['properties']['type_etablissement_precision']['maxLength']);
        self::assertContains('type_etablissement', $entree['required']);
        self::assertNotContains('type_etablissement_precision', $entree['required']);
    }

    /**
     * @param  array<string, mixed>  $surcharges
     * @return TestResponse<Response>
     */
    private function deposer(string $email, array $surcharges = []): TestResponse
    {
        return $this->anonyme()->postJson(self::DEPOT, array_merge([
            'nom_demandeur' => 'Awa Kouassi',
            'email_demandeur' => $email,
            'nom_ecole' => 'Ecole '.$email,
            'usage_prevu' => 'Formations comptabilite OHADA, promotions de 25 stagiaires.',
        ], $surcharges));
    }

    /**
     * @param  array<string, mixed>  $ligne
     * @return array{mixed, mixed}
     */
    private static function typeDe(array $ligne): array
    {
        return [$ligne['type_etablissement'], $ligne['type_etablissement_precision']];
    }

    /** @return array<string, array<string, mixed>> Les lignes de la file, par adresse du demandeur. */
    private function lignesLuesParLeSupradmin(): array
    {
        $supradmin = User::factory()->create(['institution_id' => null, 'role' => 'supradmin', 'klassci_token' => null]);
        $reponse = $this->asTenant($supradmin)->getJson(self::LISTE)->assertOk();
        $this->assertMatchesOpenApiResponse($reponse, '/admin/school-requests', 'get');
        $lignes = $reponse->json('data');
        self::assertIsArray($lignes);

        return array_column($lignes, null, 'email_demandeur');
    }
}
