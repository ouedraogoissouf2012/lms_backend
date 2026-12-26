<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\User;
use App\Services\Catalogue\CodeDeMatiereGenere;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1909 (recette du 22/12, M02) : le code d'une matière reste facultatif ; laissé vide à la
 * création, le SERVEUR en génère un, unique dans l'école ({@see CodeDeMatiereGenere}).
 *
 * - Format : les trois premières lettres du nom, sans accent, en majuscules ; `-2`, `-3`… si le
 *   code est déjà pris par une matière LOCALE de l'école (sans tenir compte de la casse, comme
 *   l'unique de #1653). Le code d'une autre école, ou d'un miroir de KLASSCI, ne compte pas.
 * - Jamais régénéré : un code donné est gardé tel quel, un PATCH vide l'efface toujours, et les
 *   matières existantes ne changent pas.
 * - La base tranche : une création concurrente qui prend le code fait recalculer.
 *
 * Vrai jeton (`asTenant`), deux établissements, les deux volets.
 */
final class UnCodeDeMatiereEstGenereTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    public function test_un_code_laisse_vide_est_genere_depuis_le_nom(): void
    {
        $gestion = $this->membre($this->ecole(), 'superAdmin');

        $this->creer($gestion, ['libelle' => 'Traitement de texte'])->assertJsonPath('data.code', 'TRA');
        $this->creer($gestion, ['libelle' => 'Économie', 'code' => ''])->assertJsonPath('data.code', 'ECO');
        $this->creer($gestion, ['libelle' => 'Anglais', 'code' => '   '])->assertJsonPath('data.code', 'ANG');
    }

    public function test_un_code_deja_pris_dans_l_ecole_donne_le_rang_suivant(): void
    {
        $ecole = $this->ecole();
        $gestion = $this->membre($ecole, 'superAdmin');
        // Saisi en minuscules : l'unique de #1653 ignore la casse, la génération aussi.
        Matiere::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => null, 'code' => 'tab-2']);

        $this->creer($gestion, ['libelle' => 'Tableur'])->assertJsonPath('data.code', 'TAB');
        $this->creer($gestion, ['libelle' => 'Tableau de bord'])->assertJsonPath('data.code', 'TAB-3');
        $this->creer($gestion, ['libelle' => 'Tablette'])->assertJsonPath('data.code', 'TAB-4');
    }

    public function test_une_autre_ecole_et_un_miroir_ne_prennent_pas_le_code(): void
    {
        $ecole = $this->ecole();
        $voisine = $this->ecole();
        Matiere::factory()->create(['institution_id' => $voisine->id, 'klassci_id' => null, 'code' => 'TAB']);
        Matiere::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => 4242, 'code' => 'TAB']);

        $this->creer($this->membre($ecole, 'superAdmin'), ['libelle' => 'Tableur'])->assertJsonPath('data.code', 'TAB');
    }

    /** La lecture est bornée EXPLICITEMENT à l'école : sans tenant, le scope global s'efface. */
    public function test_sans_tenant_seule_l_ecole_designee_est_lue(): void
    {
        $ecole = $this->ecole();
        Matiere::factory()->create(['institution_id' => $this->ecole()->id, 'klassci_id' => null, 'code' => 'TAB']);
        app(TenantManager::class)->reset();

        self::assertSame('TAB', app(CodeDeMatiereGenere::class)->libre($ecole->id, 'Tableur'));
    }

    public function test_un_code_donne_est_garde_et_un_patch_vide_l_efface_toujours(): void
    {
        $gestion = $this->membre($this->ecole(), 'superAdmin');

        $id = (int) $this->creer($gestion, ['libelle' => 'Tableur', 'code' => 'bur-tab'])->assertJsonPath('data.code', 'bur-tab')->json('data.id');

        $this->asTenant($gestion)->patchJson("/api/matieres/{$id}", ['code' => ''])->assertOk()->assertJsonPath('data.code', null);
        $this->asTenant($gestion)->patchJson("/api/matieres/{$id}", ['libelle' => 'Tableur avancé'])->assertOk()->assertJsonPath('data.code', null);
    }

    /** Volet KLASSCI : le refus précède toute génération, et rien n'est écrit. */
    public function test_une_ecole_klassci_est_refusee_sans_code_genere(): void
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);

        $this->asTenant($this->membre($ecole, 'superAdmin'))->postJson('/api/matieres', ['libelle' => 'Tableur'])
            ->assertForbidden()->assertJsonPath('reason', 'catalogue_managed_by_klassci');

        self::assertSame(0, Matiere::query()->withoutGlobalScopes()->where('institution_id', $ecole->id)->count());
    }

    /** Une création concurrente prend le code entre la lecture et l'écriture : la base refuse, on recalcule. */
    public function test_une_creation_concurrente_fait_recalculer_le_code(): void
    {
        $ecole = $this->ecole();
        $tentatives = [];

        $matiere = app(CodeDeMatiereGenere::class)->attribuer($ecole->id, 'Tableur', function (string $code) use ($ecole, &$tentatives): Matiere {
            $tentatives[] = $code;
            if (count($tentatives) === 1) {
                $this->inserer($ecole, $code);
            }

            return Matiere::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => null, 'code' => $code]);
        });

        self::assertSame(['TAB', 'TAB-2'], $tentatives);
        self::assertSame('TAB-2', $matiere->code);
    }

    /** @param  array<string, mixed>  $champs */
    private function creer(User $gestion, array $champs): TestResponse
    {
        $reponse = $this->asTenant($gestion)->postJson('/api/matieres', $champs)->assertCreated();
        $this->assertMatchesOpenApiResponse($reponse, '/matieres', 'post');

        return $reponse;
    }

    /** L'écrivain concurrent : une ligne posée directement, comme par une autre requête. */
    private function inserer(Institution $ecole, string $code): void
    {
        DB::table('matieres')->insert([
            'institution_id' => $ecole->id, 'libelle' => 'Concurrente', 'code' => $code, 'klassci_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
