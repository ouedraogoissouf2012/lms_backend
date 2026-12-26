<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1909 (recette du 22/12, M01) : une matière se crée sans coefficient ni crédit imposés.
 *
 * Avant : une valeur effacée (null) rendait 422, et une valeur absente devenait 1, inventé par la
 * requête, par le créateur et par la base. L'école qui ne pondère rien saisissait des 1/1 fictifs.
 *
 * Désormais : absent ou effacé, le coefficient (le crédit) est NUL en base, et l'API rend `null`,
 * jamais un 1 inventé. Les bornes d'une valeur DONNÉE ne changent pas. Une école KLASSCI ne compose
 * toujours pas son catalogue : la valeur officielle reste celle de KLASSCI.
 *
 * Le poids d'une matière sans coefficient dans une moyenne : le neutre, {@see UneMatiereSansCoefficientPeseLeNeutreTest}.
 *
 * Vrai jeton (`asTenant`), deux établissements, les deux volets.
 */
final class UneMatiereSansCoefficientNiCreditTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    public function test_une_matiere_se_cree_avec_son_seul_nom(): void
    {
        $ecole = $this->ecole();

        $reponse = $this->creer($this->membre($ecole, 'superAdmin'), ['libelle' => 'Traitement de texte'])->assertCreated();

        $reponse->assertJsonPath('data.coefficient', null)->assertJsonPath('data.credit', null);
        self::assertSame([null, null], $this->stockes((int) $reponse->json('data.id')));
    }

    public function test_une_valeur_effacee_n_est_plus_refusee(): void
    {
        $gestion = $this->membre($this->ecole(), 'superAdmin');

        $nulle = $this->creer($gestion, ['libelle' => 'Tableur', 'coefficient' => null, 'credit' => null])->assertCreated();
        // Un champ vidé à l'écran arrive en chaîne vide : `ConvertEmptyStringsToNull` en fait un null.
        $vide = $this->creer($gestion, ['libelle' => 'Présentation', 'coefficient' => '', 'credit' => ''])->assertCreated();

        self::assertSame([null, null], $this->stockes((int) $nulle->json('data.id')));
        self::assertSame([null, null], $this->stockes((int) $vide->json('data.id')));
    }

    public function test_une_valeur_donnee_est_gardee_et_ses_bornes_tiennent(): void
    {
        $gestion = $this->membre($this->ecole(), 'superAdmin');

        $this->creer($gestion, ['libelle' => 'Comptabilité', 'coefficient' => 3, 'credit' => 5])->assertCreated()
            ->assertJsonPath('data.coefficient', 3)->assertJsonPath('data.credit', 5);
        $this->asTenant($gestion)->postJson('/api/matieres', ['libelle' => 'Hors bornes', 'coefficient' => 0, 'credit' => 61])
            ->assertUnprocessable()->assertJsonValidationErrors(['coefficient', 'credit']);
        $this->asTenant($gestion)->postJson('/api/matieres', ['libelle' => 'Hors bornes', 'coefficient' => 21, 'credit' => 'un'])
            ->assertUnprocessable()->assertJsonValidationErrors(['coefficient', 'credit']);
        self::assertSame(1, Matiere::query()->withoutGlobalScopes()->count());
    }

    public function test_un_patch_a_null_efface_et_un_champ_absent_garde_sa_valeur(): void
    {
        $ecole = $this->ecole();
        $gestion = $this->membre($ecole, 'superAdmin');
        $matiere = $this->ponderee($ecole);

        $this->modifier($gestion, $matiere, ['coefficient' => null])
            ->assertJsonPath('data.coefficient', null)->assertJsonPath('data.credit', 6);
        $this->modifier($gestion, $matiere, ['credit' => ''])
            ->assertJsonPath('data.coefficient', null)->assertJsonPath('data.credit', null);

        self::assertSame([null, null], $this->stockes($matiere->id));
    }

    public function test_un_effacement_ne_traverse_pas_les_ecoles(): void
    {
        $matiere = $this->ponderee($this->ecole());
        $voisine = $this->membre($this->ecole(), 'superAdmin');

        $this->asTenant($voisine)->patchJson("/api/matieres/{$matiere->id}", ['coefficient' => null, 'credit' => null])->assertNotFound();

        self::assertSame([4, 6], $this->stockes($matiere->id));
    }

    /** Volet KLASSCI : la valeur officielle n'est jamais écrasée, même effacée à l'écran. */
    public function test_le_catalogue_klassci_reste_en_lecture_seule(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);
        $this->asTenant($this->membre($klassci, 'superAdmin'))
            ->postJson('/api/matieres', ['libelle' => 'Matière de KLASSCI', 'coefficient' => null, 'credit' => null])
            ->assertForbidden()->assertJsonPath('reason', 'catalogue_managed_by_klassci');
        self::assertSame(0, Matiere::query()->withoutGlobalScopes()->where('institution_id', $klassci->id)->count());

        $autonome = $this->ecole();
        $miroir = Matiere::factory()->create(['institution_id' => $autonome->id, 'klassci_id' => 4242, 'coefficient' => 4, 'credit' => 6]);
        $this->asTenant($this->membre($autonome, 'superAdmin'))
            ->patchJson("/api/matieres/{$miroir->id}", ['coefficient' => null, 'credit' => null])
            ->assertForbidden()->assertJsonPath('reason', 'catalogue_managed_by_klassci');
        self::assertSame([4, 6], $this->stockes($miroir->id));
    }

    /** Chaque lecture rend `null`, jamais 1 : la page (qui plantait sur un null), les listes, le programme. */
    public function test_les_lectures_rendent_null(): void
    {
        $ecole = $this->ecole();
        $gestion = $this->membre($ecole, 'superAdmin');
        $formateur = $this->membre($ecole, 'enseignant');
        $classe = $this->classe($ecole, '6e A');
        $matiere = Matiere::query()->findOrFail((int) $this->creer($gestion, ['libelle' => 'Bureautique'])->json('data.id'));
        $this->programme($classe, $matiere, $formateur);

        $page = $this->asTenant($formateur)->getJson("/api/lms/matieres/{$matiere->id}")->assertOk();
        $page->assertJsonPath('data.matiere.coefficient', null)->assertJsonPath('data.statistiques.coefficient', null);
        $carte = $this->asTenant($formateur)->getJson('/api/lms/teacher/my-matieres')->assertOk();
        $carte->assertJsonPath('data.0.id', $matiere->id)->assertJsonPath('data.0.coefficient', null);
        $admin = $this->asTenant($gestion)->getJson('/api/admin/matieres')->assertOk();
        $admin->assertJsonPath('data.matieres.0.coefficient', null)
            ->assertJsonPath('data.matieres.0.edition.coefficient', null)
            ->assertJsonPath('data.matieres.0.edition.credit', null);
        $this->asTenant($gestion)->getJson("/api/lms/classes/{$classe->id}")->assertOk()
            ->assertJsonPath('data.matieres_disponibles.0.coefficient', null)
            ->assertJsonPath('data.matieres_disponibles.0.coefficient_classe', null);
    }

    /** @param  array<string, mixed>  $champs */
    private function creer(User $gestion, array $champs): TestResponse
    {
        $reponse = $this->asTenant($gestion)->postJson('/api/matieres', $champs);
        $this->assertMatchesOpenApiResponse($reponse, '/matieres', 'post');

        return $reponse;
    }

    /** @param  array<string, mixed>  $champs */
    private function modifier(User $gestion, Matiere $matiere, array $champs): TestResponse
    {
        $reponse = $this->asTenant($gestion)->patchJson("/api/matieres/{$matiere->id}", $champs)->assertOk();
        $this->assertMatchesOpenApiResponse($reponse, '/matieres/{matiere}', 'patch');

        return $reponse;
    }

    private function ponderee(Institution $ecole): Matiere
    {
        return Matiere::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => null, 'coefficient' => 4, 'credit' => 6]);
    }

    /** @return array{0: int|null, 1: int|null} le coefficient et le crédit tels qu'en base */
    private function stockes(int $matiere): array
    {
        $ligne = Matiere::query()->withoutGlobalScopes()->whereKey($matiere)->firstOrFail(['coefficient', 'credit']);

        return [
            $ligne->coefficient === null ? null : (int) $ligne->coefficient,
            $ligne->credit === null ? null : (int) $ligne->credit,
        ];
    }
}
