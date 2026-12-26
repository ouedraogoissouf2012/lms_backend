<?php

declare(strict_types=1);

namespace Tests\Feature\Classe;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1969 (même écart que #1957, ailleurs) — dans une école créée depuis le LMS, la filière et le niveau LOCAUX d'une
 * classe se lisent partout où la classe paraît, dans la forme de sa fiche (`GET /lms/classes/{id}`) :
 *
 * - le bloc `classe` du tableau de bord de l'apprenant (`GET /proxy/me/dashboard`), qui codait `null` ;
 * - les classes d'un enseignant dans l'annuaire détaillé (`GET /lms/enseignants?with_details=true`), idem.
 *
 * Les classes sont écrites par les routes du produit, lues par de vrais jetons, dans DEUX écoles qui portent les
 * mêmes libellés et les mêmes codes de structure : une lecture qui prendrait la filière de la voisine se verrait à
 * l'id. Chaque vue est comparée à la fiche ET à l'attendu écrit ici : deux vues également fausses ne passent pas.
 * Aucun id n'est écrit en dur. Le volet KLASSCI n'est pas touché (ses lecteurs relaient KLASSCI).
 */
final class LeRattachementSeLitPartoutTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const TABLEAU = '/api/proxy/me/dashboard';

    private const ANNUAIRE = '/api/lms/enseignants?with_details=true';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
    }

    public function test_le_tableau_de_bord_de_l_apprenant_dit_le_rattachement_de_sa_classe(): void
    {
        $voisine = $this->ecole();
        $this->ecrireLesClasses($voisine, $this->membre($voisine, 'admin'));
        $ecole = $this->ecole();
        $gestion = $this->membre($ecole, 'coordinateur');
        ['attendu' => $attendu, 'ids' => $ids] = $this->ecrireLesClasses($ecole, $gestion);

        foreach ($ids as $libelle => $id) {
            $apprenant = $this->membre($ecole, 'etudiant');
            $this->inscrire($apprenant, Classe::query()->withoutGlobalScopes()->findOrFail($id), 'actif');

            $tableau = $this->asTenant($apprenant)->getJson(self::TABLEAU)->assertOk()->assertJsonPath('data.classe.id', $id);
            $this->assertMatchesOpenApiResponse($tableau, '/proxy/me/dashboard', 'get');

            $vue = self::rattachement((array) $tableau->json('data.classe'));
            self::assertSame($attendu[$libelle], $vue, "le tableau de bord ne dit pas le rattachement écrit de « {$libelle} »");
            self::assertSame($this->selonLaFiche($gestion, $id), $vue, "le tableau de bord ne dit pas ce que dit la fiche de « {$libelle} »");
        }
    }

    public function test_les_classes_d_un_enseignant_disent_leur_rattachement(): void
    {
        $voisine = $this->ecole();
        $this->ecrireLesClasses($voisine, $this->membre($voisine, 'admin'), $this->membre($voisine, 'enseignant'));
        $ecole = $this->ecole();
        $gestion = $this->membre($ecole, 'coordinateur');
        $enseignant = $this->membre($ecole, 'enseignant');
        ['attendu' => $attendu, 'ids' => $ids] = $this->ecrireLesClasses($ecole, $gestion, $enseignant);

        $annuaire = $this->asTenant($gestion)->getJson(self::ANNUAIRE)->assertOk();
        $this->assertMatchesOpenApiResponse($annuaire, '/lms/enseignants', 'get');
        // Seul l'enseignant de l'école : celui de la voisine, aux mêmes classes, ne fuit pas.
        $annuaire->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $enseignant->id);

        $selonLAnnuaire = [];
        foreach ((array) $annuaire->json('data.0.classes') as $classe) {
            self::assertIsArray($classe);
            self::assertSame(['id', 'nom', 'filiere', 'niveau'], array_keys($classe));
            [$id, $nom] = [$classe['id'], $classe['nom']];
            self::assertIsInt($id);
            self::assertIsString($nom);
            self::assertSame($ids[$nom] ?? null, $id, "classe inattendue : « {$nom} »");
            $selonLAnnuaire[$nom] = self::rattachement($classe);
            self::assertSame($this->selonLaFiche($gestion, $id), $selonLAnnuaire[$nom], "l'annuaire ne dit pas ce que dit la fiche de « {$nom} »");
        }
        ksort($selonLAnnuaire);

        self::assertSame($attendu, $selonLAnnuaire, "l'annuaire ne dit pas le rattachement écrit");
    }

    /**
     * Trois classes, une par cas : rattachée à une filière et à un niveau ; à sa seule filière ; sans rattachement.
     * Par la route de création, sous le vrai jeton de la gestion. Un enseignant donné est désigné sur une matière de
     * chacune, par le service de l'écran de gestion.
     *
     * @return array{attendu: array<string, array{filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null}>, ids: array<string, int>}
     */
    private function ecrireLesClasses(Institution $ecole, User $gestion, ?User $enseignant = null): array
    {
        $filiere = ['id' => $this->structure('filieres', $ecole, 'Commerce', 'COM'), 'nom' => 'Commerce', 'code' => 'COM'];
        $niveau = ['id' => $this->structure('niveaux_etudes', $ecole, 'Licence 1', 'L1'), 'nom' => 'Licence 1', 'code' => 'L1'];

        $ids = [
            'L1 Commerce' => $this->creer($gestion, ['libelle' => 'L1 Commerce', 'filiere_id' => $filiere['id'], 'niveau_id' => $niveau['id']]),
            'L2 Commerce' => $this->creer($gestion, ['libelle' => 'L2 Commerce', 'filiere_id' => $filiere['id']]),
            'Sans rattachement' => $this->creer($gestion, ['libelle' => 'Sans rattachement']),
        ];

        if ($enseignant !== null) {
            $matiere = $this->matiere($ecole, 'Gestion');
            foreach ($ids as $id) {
                $this->programme(Classe::query()->withoutGlobalScopes()->findOrFail($id), $matiere, $enseignant);
            }
        }

        return ['ids' => $ids, 'attendu' => [
            'L1 Commerce' => ['filiere' => $filiere, 'niveau' => $niveau],
            'L2 Commerce' => ['filiere' => $filiere, 'niveau' => null],
            'Sans rattachement' => ['filiere' => null, 'niveau' => null],
        ]];
    }

    /** @param  array<string, mixed>  $champs */
    private function creer(User $gestion, array $champs): int
    {
        $id = $this->asTenant($gestion)->postJson('/api/classes', $champs)->assertCreated()->json('data.id');
        self::assertIsInt($id);

        return $id;
    }

    private function structure(string $table, Institution $ecole, string $libelle, string $code): int
    {
        return (int) DB::table($table)->insertGetId([
            'institution_id' => $ecole->getKey(), 'libelle' => $libelle, 'code' => $code, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{filiere: mixed, niveau: mixed} */
    private function selonLaFiche(User $gestion, int $id): array
    {
        return self::rattachement((array) $this->asTenant($gestion)->getJson("/api/lms/classes/{$id}")->assertOk()->json('data.classe'));
    }

    /**
     * Une clé ABSENTE se lit `'absent'`, jamais `null` : une vue muette ne passe pas pour une vue qui dit `null`.
     *
     * @param  array<array-key, mixed>  $vue
     * @return array{filiere: mixed, niveau: mixed}
     */
    private static function rattachement(array $vue): array
    {
        return [
            'filiere' => array_key_exists('filiere', $vue) ? $vue['filiere'] : 'absent',
            'niveau' => array_key_exists('niveau', $vue) ? $vue['niveau'] : 'absent',
        ];
    }
}
