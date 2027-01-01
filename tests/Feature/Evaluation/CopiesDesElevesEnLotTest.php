<?php

declare(strict_types=1);

namespace Tests\Feature\Evaluation;

use App\Models\Evaluation;
use App\Models\EvaluationSubmission;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * frontend_lms#913 (F4a) : `ownedByAny()`, la forme en lot de `ownedBy()`, ramène exactement les copies que la forme
 * unitaire ramène pour chaque élève, et leur réunion pour plusieurs : une seule règle, deux formes. Le bruit : une
 * copie d'un autre élève de l'école, et un homonyme d'une autre école qui porte le même identifiant KLASSCI.
 */
final class CopiesDesElevesEnLotTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_forme_en_lot_ramene_les_copies_de_la_forme_unitaire(): void
    {
        $ecole = Institution::factory()->create();
        $autre = Institution::factory()->create();
        $auteur = $this->eleve($ecole, null);
        $davant = $this->eleve($ecole, 4_310_001);
        $sansCopie = $this->eleve($ecole, 4_310_002);
        $voisin = $this->eleve($ecole, null);
        $homonyme = $this->eleve($autre, 4_310_001);

        $evaluation = Evaluation::factory()->create(['institution_id' => $ecole->id]);
        $ailleurs = Evaluation::factory()->create(['institution_id' => $autre->id]);
        $this->copie($evaluation, $auteur->id, null, 1);
        $this->copie($evaluation, $auteur->id, null, 2);
        $this->copie($evaluation, null, 4_310_001, 3);
        $this->copie($evaluation, $voisin->id, null, 1);
        $this->copie($ailleurs, null, 4_310_001, 1);
        $this->copie($ailleurs, $homonyme->id, null, 2);

        $eleves = [$auteur, $davant, $sansCopie];
        $reunion = [];
        foreach ($eleves as $eleve) {
            $unitaire = self::ids(EvaluationSubmission::query()->ownedBy($eleve));
            self::assertSame($unitaire, self::ids(EvaluationSubmission::query()->ownedByAny($ecole->id, [$eleve])));
            $reunion = [...$reunion, ...$unitaire];
        }
        sort($reunion);

        self::assertCount(3, $reunion, 'deux copies de l\'auteur, une d\'avant par l\'identifiant KLASSCI');
        self::assertSame($reunion, self::ids(EvaluationSubmission::query()->ownedByAny($ecole->id, $eleves)));
        self::assertSame([], self::ids(EvaluationSubmission::query()->ownedByAny(null, $eleves)), 'sans école, rien');
        self::assertSame([], self::ids(EvaluationSubmission::query()->ownedByAny($ecole->id, [])), 'sans élève, rien');
    }

    private function eleve(Institution $ecole, ?int $klassci): User
    {
        return User::factory()->create(['institution_id' => $ecole->id, 'role' => 'etudiant', 'klassci_id' => $klassci]);
    }

    private function copie(Evaluation $evaluation, ?int $auteur, ?int $klassci, int $tentative): void
    {
        EvaluationSubmission::factory()->create([
            'evaluation_id' => $evaluation->id, 'institution_id' => $evaluation->institution_id, 'student_id' => $auteur,
            'klassci_etudiant_id' => $klassci, 'attempt' => $tentative, 'status' => 'soumis', 'feedback' => null,
        ]);
    }

    /**
     * @param  Builder<EvaluationSubmission>  $copies
     * @return list<int>
     */
    private static function ids(Builder $copies): array
    {
        $ids = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $copies->withoutGlobalScopes()->pluck('id')->all());
        sort($ids);

        return $ids;
    }
}
