<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Evaluation;
use App\Models\EvaluationSubmission;
use App\Models\User;
use App\Services\Evaluation\AuteurDeLEvaluation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * frontend_lms#913 (F4a) : les chiffres d'une évaluation, pour le personnel. La gestion les lit sur toutes, le
 * formateur sur celles dont il est l'auteur ({@see AuteurDeLEvaluation}) ; toute autre ligne garde `chiffres: null`.
 *
 * Par élève de la classe, sa copie remise (hors entraînement, {@see EvaluationSubmission::scopeASynchroniser()}),
 * retenue par {@see CopiesRetenues} : `rendus` les compte, `a_corriger` compte celles encore soumises, et
 * `moyenne_sur_20` est la moyenne des notes des copies corrigées, même si les résultats ne sont pas encore
 * visibles des élèves (le personnel les voit). Une seule requête, quel que soit le nombre d'évaluations ou d'élèves.
 */
final class ChiffresDesEvaluations
{
    /**
     * @param  list<array{quand: CarbonImmutable, evaluation: Evaluation, ligne: array<string, mixed>}>  $evaluations
     * @param  Collection<int, User>  $eleves
     * @return list<array{quand: CarbonImmutable, evaluation: Evaluation, ligne: array<string, mixed>}>
     */
    public function poser(array $evaluations, Collection $eleves, int $ecole, User $lecteur, LecteurDeLaFiche $role): array
    {
        $chiffrees = array_filter($evaluations, static fn (array $e): bool => $role === LecteurDeLaFiche::Gestion
            || ($role === LecteurDeLaFiche::Formateur && AuteurDeLEvaluation::est($e['evaluation'], $lecteur)));
        if ($chiffrees === []) {
            return $evaluations;
        }

        $copies = self::copies($ecole, $eleves, array_values(array_map(static fn (array $e): int => $e['evaluation']->id, $chiffrees)));
        $posees = [];
        foreach ($evaluations as $i => $e) {
            if (isset($chiffrees[$i])) {
                $e['ligne']['chiffres'] = self::chiffres($copies[$e['evaluation']->id] ?? [], $eleves->count());
            }
            $posees[] = $e;
        }

        return $posees;
    }

    /**
     * @param  array<int, EvaluationSubmission>  $retenues  par élève
     * @return array{effectif: int, rendus: int, a_corriger: int, moyenne_sur_20: float|null}
     */
    private static function chiffres(array $retenues, int $effectif): array
    {
        $notes = [];
        foreach ($retenues as $copie) {
            if ($copie->status === 'corrige' && is_numeric($copie->note_sur_20)) {
                $notes[] = (float) $copie->note_sur_20;
            }
        }

        return [
            'effectif' => $effectif,
            'rendus' => count($retenues),
            'a_corriger' => count(array_filter($retenues, static fn (EvaluationSubmission $c): bool => $c->status !== 'corrige')),
            'moyenne_sur_20' => $notes === [] ? null : round(array_sum($notes) / count($notes), 2),
        ];
    }

    /**
     * La copie retenue de chaque élève de la classe, par évaluation puis par élève.
     *
     * @param  Collection<int, User>  $eleves
     * @param  list<int>  $evaluationIds
     * @return array<int, array<int, EvaluationSubmission>>
     */
    private static function copies(int $ecole, Collection $eleves, array $evaluationIds): array
    {
        $parKlassci = [];
        foreach ($eleves as $eleve) {
            if ($eleve->klassci_id !== null) {
                $parKlassci[$eleve->klassci_id] = $eleve->id;
            }
        }
        $classe = array_flip(array_map(static fn (User $e): int => $e->id, $eleves->all()));
        $lues = EvaluationSubmission::query()->aSynchroniser()->ownedByAny($ecole, $eleves)
            ->whereIn('evaluation_id', $evaluationIds)
            ->orderBy('id')
            ->get(['id', 'evaluation_id', 'student_id', 'klassci_etudiant_id', 'status', 'note_sur_20']);

        $parEvaluation = [];
        foreach (CopiesRetenues::parCle($lues, static fn (EvaluationSubmission $c): string => $c->evaluation_id.':'.self::eleveDe($c, $classe, $parKlassci)) as $copie) {
            $eleve = self::eleveDe($copie, $classe, $parKlassci);
            if ($eleve !== null) {
                $parEvaluation[$copie->evaluation_id][$eleve] = $copie;
            }
        }

        return $parEvaluation;
    }

    /**
     * L'élève d'une copie, par la règle de {@see EvaluationSubmission::scopeOwnedByAny()} : son auteur, sinon, sans
     * auteur, son identifiant KLASSCI.
     *
     * @param  array<int, int>  $classe
     * @param  array<int|string, int>  $parKlassci
     */
    private static function eleveDe(EvaluationSubmission $copie, array $classe, array $parKlassci): ?int
    {
        if ($copie->student_id !== null) {
            return isset($classe[$copie->student_id]) ? $copie->student_id : null;
        }

        return $copie->klassci_etudiant_id === null ? null : ($parKlassci[$copie->klassci_etudiant_id] ?? null);
    }
}
