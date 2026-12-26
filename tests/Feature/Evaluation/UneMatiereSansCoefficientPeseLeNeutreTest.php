<?php

declare(strict_types=1);

namespace Tests\Feature\Evaluation;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\Evaluation;
use App\Models\EvaluationQuestion;
use App\Models\EvaluationSubmission;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\User;
use App\Services\Evaluation\Student\CoefficientsDesMatieres;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1909 : une matière SANS coefficient pèse le neutre (1) dans la moyenne générale, la règle déjà
 * écrite par #1676 ({@see CoefficientsDesMatieres}) : coefficient de la classe, à défaut celui de la
 * matière, à défaut 1. Ni exclue, ni comptée pour zéro, et AUCUNE valeur n'est stockée pour cela.
 *
 * | matière  | coefficient | moyenne | poids appliqué |
 * |----------|-------------|---------|----------------|
 * | Maths    | 3           | 10      | 3              |
 * | Physique | aucun       | 16      | 1 (le neutre)  |
 *
 * Moyenne générale : (10 × 3 + 16 × 1) / 4 = 11,5. Exclue, elle vaudrait 10 ; comptée pour zéro, 10
 * aussi ; une moyenne simple, 13. La même dans le bilan de la classe ET dans « Mes notes ».
 *
 * Vraie route, vrai jeton (`asTenant`), réponses validées contre l'OpenAPI.
 */
final class UneMatiereSansCoefficientPeseLeNeutreTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    public function test_le_bilan_de_la_classe_pese_la_matiere_sans_coefficient_au_neutre(): void
    {
        [$ecole, $classe, $eleve, $maths, $physique] = $this->jeuDeNotes();

        $reponse = $this->asTenant($this->membre($ecole, 'coordinateur'))->getJson("/api/lms/classes/{$classe->id}/resultats");
        $this->assertMatchesOpenApiResponse($reponse, '/lms/classes/{classe}/resultats', 'get');

        $reponse->assertOk()->assertJsonPath('data.eleves.0.compte_id', $eleve->id)->assertJsonPath('data.eleves.0.moyenne_generale', 11.5);
        // Le bilan dit le poids APPLIQUÉ, pas une valeur stockée : 1 pour la matière qui n'en a pas.
        self::assertSame(
            [[$maths->id, 3], [$physique->id, 1]],
            array_map(static fn (array $m): array => [$m['matiere_id'], $m['coefficient']], (array) $reponse->json('data.matieres')),
        );
    }

    public function test_mes_notes_pese_la_matiere_sans_coefficient_au_neutre(): void
    {
        [, , $eleve] = $this->jeuDeNotes();

        $reponse = $this->asTenant($eleve)->getJson('/api/my-grades');
        $this->assertMatchesOpenApiResponse($reponse, '/my-grades', 'get');

        $reponse->assertOk()->assertJsonPath('data.moyenne_generale', 11.5);
        self::assertSame([['Maths', 10, 3], ['Physique', 16, 1]], array_values(array_map(
            static fn (array $m): array => [$m['matiere_nom'], $m['moyenne'], $m['coefficient'] ?? 'absent'],
            (array) $reponse->json('data.matieres'),
        )));
    }

    /** Volet KLASSCI : un miroir sans coefficient pèse le neutre, lu dans SON école seulement. */
    public function test_volet_klassci_un_miroir_sans_coefficient_pese_le_neutre(): void
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);
        $autre = $this->ecole(InstitutionMode::Klassci);
        Classe::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => 77]);
        $this->sansCoefficient(Matiere::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => 31]));
        // La même identité KLASSCI ailleurs, pondérée : jamais lue pour cette école.
        Matiere::factory()->create(['institution_id' => $autre->id, 'klassci_id' => 31, 'coefficient' => 5]);
        $evaluation = $this->evaluation($ecole, ['klassci_matiere_id' => 31, 'klassci_classe_id' => 77]);

        self::assertSame(
            [$evaluation->id => CoefficientsDesMatieres::NEUTRE],
            app(CoefficientsDesMatieres::class)->pour([$evaluation]),
        );
    }

    /** @return array{0: Institution, 1: Classe, 2: User, 3: Matiere, 4: Matiere} */
    private function jeuDeNotes(): array
    {
        $ecole = $this->ecole();
        $classe = $this->classe($ecole, '6e A');
        $eleve = $this->membre($ecole, 'etudiant');
        $this->inscrire($eleve, $classe, 'actif');
        $maths = $this->matiere($ecole, 'Maths');
        $maths->forceFill(['coefficient' => 3])->save();
        $physique = $this->sansCoefficient($this->matiere($ecole, 'Physique'));
        foreach ([[$maths, '10.00'], [$physique, '16.00']] as [$matiere, $note]) {
            // Au programme SANS coefficient de classe : c'est celui de la matière qui s'applique.
            DB::table('classe_matiere')->insert([
                'classe_id' => $classe->id, 'matiere_id' => $matiere->id, 'institution_id' => $ecole->id,
                'coefficient' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->noter($this->evaluation($ecole, ['classe_id' => $classe->id, 'matiere_id' => $matiere->id, 'matiere_nom' => $matiere->libelle]), $eleve, $note);
        }

        return [$ecole, $classe, $eleve, $maths, $physique];
    }

    private function sansCoefficient(Matiere $matiere): Matiere
    {
        $matiere->forceFill(['coefficient' => null, 'credit' => null])->save();

        return $matiere;
    }

    /** @param  array<string, mixed>  $attributs */
    private function evaluation(Institution $ecole, array $attributs): Evaluation
    {
        $evaluation = Evaluation::factory()->create(array_merge([
            'institution_id' => $ecole->id,
            'classe_id' => null, 'matiere_id' => null, 'klassci_classe_id' => null, 'klassci_matiere_id' => null,
            'klassci_evaluation_id' => null, 'klassci_enseignant_id' => null,
            'coefficient' => '1.00', 'is_published' => true, 'show_results' => true, 'status' => 'terminee',
            'date_evaluation' => now()->subDays(2), 'duree_minutes' => 60,
        ], $attributs));
        EvaluationQuestion::factory()->create(['evaluation_id' => $evaluation->id, 'type' => 'qcm', 'options' => ['a', 'b'], 'correct_answers' => ['a']]);

        return $evaluation;
    }

    private function noter(Evaluation $evaluation, User $eleve, string $note): void
    {
        EvaluationSubmission::factory()->create([
            'evaluation_id' => $evaluation->id, 'institution_id' => $evaluation->institution_id,
            'student_id' => $eleve->id, 'klassci_etudiant_id' => $eleve->klassci_id, 'attempt' => 1,
            'status' => 'soumis', 'feedback' => null, 'score' => $note, 'note_sur_20' => $note, 'submitted_at' => now(),
        ]);
    }
}
