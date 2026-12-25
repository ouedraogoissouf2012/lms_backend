<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Models\Institution;
use App\Models\Matiere;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * #1909 : la migration qui RELÂCHE `matieres.coefficient` et `matieres.credit` (NOT NULL, défaut 1)
 * en colonnes nullables SANS défaut. Elle n'ajoute rien et ne réécrit aucune ligne.
 *
 * Ce qu'elle doit garder, lu sur le schéma réel (les trois jambes de la CI) :
 * - la définition d'origine : un entier SIGNÉ, sans commentaire (Laravel 12 perd, au `change()`,
 *   tout attribut non redéclaré) ;
 * - la colonne virtuelle `code_local` et l'unique `(institution_id, code_local)` de #1653, que
 *   SQLite traverse en RECONSTRUISANT la table.
 *
 * Son retour arrière refuse tant qu'une matière n'a pas de valeur : il ne fabrique pas de 1.
 */
final class CoefficientEtCreditFacultatifsEnBaseTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_26_110000_matieres_coefficient_et_credit_facultatifs.php';

    public function test_les_deux_colonnes_sont_des_entiers_signes_nullables_sans_defaut(): void
    {
        foreach (['coefficient', 'credit'] as $nom) {
            $colonne = $this->colonne($nom);

            self::assertTrue($colonne['nullable'], "{$nom} doit admettre l'absence de valeur.");
            self::assertNull($colonne['default'], "{$nom} ne doit plus porter de 1 par défaut.");
            self::assertContains(strtolower((string) $colonne['type_name']), ['integer', 'int'], "{$nom} reste un entier.");
            self::assertStringNotContainsString('unsigned', strtolower((string) $colonne['type']), "{$nom} reste signé.");
            self::assertEmpty($colonne['comment'], "{$nom} ne gagne aucun commentaire.");
        }
    }

    public function test_la_colonne_virtuelle_et_l_unicite_du_code_tiennent(): void
    {
        $generation = $this->colonne('code_local')['generation'];
        self::assertIsArray($generation);
        self::assertSame('virtual', $generation['type']);
        self::assertTrue(Schema::hasIndex('matieres', 'matieres_ecole_code_local_unique'));

        $ecole = Institution::factory()->create();
        $this->inserer($ecole, 'BUR-1');
        $this->inserer(Institution::factory()->create(), 'BUR-1');

        // La base, et elle seule, refuse le doublon (la casse n'y compte pas) — pas la colonne nulle.
        $this->expectException(UniqueConstraintViolationException::class);
        $this->inserer($ecole, 'bur-1');
    }

    public function test_le_retour_arriere_refuse_tant_qu_une_matiere_n_a_pas_de_valeur(): void
    {
        $matiere = Matiere::factory()->create(['klassci_id' => null, 'coefficient' => 2, 'credit' => null]);

        try {
            $this->migration()->down();
            self::fail('Le retour arrière devait refuser.');
        } catch (RuntimeException $refus) {
            self::assertStringContainsString('1 matière(s) sans coefficient ou sans crédit', $refus->getMessage());
        }

        // Rien n'a été touché : la colonne admet toujours le nul, la ligne garde ses valeurs.
        self::assertTrue($this->colonne('credit')['nullable']);
        self::assertSame([2, null], [
            (int) $matiere->fresh()?->coefficient,
            $matiere->fresh()?->credit,
        ]);
    }

    /** @return array<string, mixed> */
    private function colonne(string $nom): array
    {
        foreach (Schema::getColumns('matieres') as $colonne) {
            if ($colonne['name'] === $nom) {
                return $colonne;
            }
        }
        self::fail("Colonne matieres.{$nom} absente.");
    }

    private function inserer(Institution $ecole, string $code): void
    {
        DB::table('matieres')->insert([
            'institution_id' => $ecole->id, 'libelle' => 'Matière '.$code, 'code' => $code, 'klassci_id' => null,
            'coefficient' => null, 'credit' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function migration(): Migration
    {
        $migration = require database_path('migrations/'.self::MIGRATION);
        self::assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
