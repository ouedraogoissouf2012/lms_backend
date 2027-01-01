<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\Evaluation;
use App\Models\EvaluationSubmission;
use App\Models\User;
use App\Services\Evaluation\Student\ResultatsVisibles;
use App\Services\Suivi\Decrochage\EvaluationsDeLaClasse;
use App\Services\Suivi\Decrochage\RemisesManquees;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2) : les évaluations du programme, celles qu'un élève de la classe voit
 * ({@see EvaluationsDeLaClasse}, par volet), rangées à leur OUVERTURE. Le vocabulaire est celui de l'appli : une
 * « évaluation » avec sa fenêtre, « Soumis », « Corrigé » ; le LMS n'a pas d'objet « devoir ».
 *
 * Le statut, pour l'apprenant, par la règle des copies de {@see RemisesManquees} (soumise ou corrigée, hors
 * entraînement, `ownedBy`) et la seule règle de fin ({@see Evaluation::finPrevue()}) :
 * `a_venir` avant l'ouverture ; `soumis` ou `corrige` dès qu'une copie est remise ; sans copie, `a_faire` puis
 * `manquee` pour une évaluation en ligne, `en_cours` puis `terminee` pour une évaluation sur papier. La note n'est
 * rendue que si les résultats sont visibles ({@see ResultatsVisibles}). Pour le personnel, le seul statut du temps :
 * `a_venir`, `en_cours`, `terminee`.
 */
final class EvaluationsPourLEleve
{
    /** @return list<array{quand: CarbonImmutable, ligne: array<string, mixed>}> par ouverture, puis id */
    public function de(EvaluationsDeLaClasse $volet, Classe $classe, ?User $apprenant, CarbonInterface $du, CarbonInterface $au, CarbonInterface $maintenant): array
    {
        $evaluations = $volet->de($classe)
            ->whereBetween('date_evaluation', [$du, $au])
            ->orderBy('date_evaluation')
            ->orderBy('id')
            ->get(['id', 'titre', 'matiere_nom', 'enseignant_nom', 'is_online', 'status', 'date_evaluation', 'deadline_at', 'duree_minutes', 'coefficient', 'show_results']);
        $copies = $apprenant === null ? [] : self::copies($apprenant, $evaluations->modelKeys());

        $lues = [];
        foreach ($evaluations as $evaluation) {
            $ouverture = $evaluation->date_evaluation;
            if ($ouverture === null) {
                continue;
            }
            $copie = $copies[$evaluation->id] ?? null;
            $lues[] = ['quand' => CarbonImmutable::instance($ouverture)->utc(), 'ligne' => [
                'id' => $evaluation->id,
                'titre' => $evaluation->titre,
                'matiere' => $evaluation->matiere_nom,
                'enseignant' => $evaluation->enseignant_nom,
                'en_ligne' => $evaluation->is_online === true,
                'ouverture' => CarbonImmutable::instance($ouverture)->utc()->toIso8601String(),
                'fin' => $evaluation->finPrevue()?->copy()->utc()->toIso8601String(),
                'duree_minutes' => $evaluation->duree_minutes,
                'coefficient' => (float) $evaluation->coefficient,
                'statut' => self::statut($evaluation, $copie, $apprenant !== null, $maintenant),
                'note_sur_20' => $copie !== null && $copie->status === 'corrige' && ResultatsVisibles::pour($evaluation) && is_numeric($copie->note_sur_20)
                    ? (float) $copie->note_sur_20 : null,
            ]];
        }

        return $lues;
    }

    private static function statut(Evaluation $evaluation, ?EvaluationSubmission $copie, bool $apprenant, CarbonInterface $maintenant): string
    {
        if ($evaluation->date_evaluation === null || $maintenant->lessThan($evaluation->date_evaluation)) {
            return 'a_venir';
        }
        if ($apprenant && $copie !== null) {
            return $copie->status === 'corrige' ? 'corrige' : 'soumis';
        }
        $enLigne = $apprenant && $evaluation->is_online === true;
        if (! $evaluation->estTermineeA($maintenant)) {
            return $enLigne ? 'a_faire' : 'en_cours';
        }

        return $enLigne ? 'manquee' : 'terminee';
    }

    /**
     * La copie remise de l'apprenant pour chaque évaluation, en une requête : une corrigée l'emporte sur une soumise,
     * la plus récente sinon.
     *
     * @param  array<int, mixed>  $evaluationIds
     * @return array<int, EvaluationSubmission>
     */
    private static function copies(User $apprenant, array $evaluationIds): array
    {
        if ($evaluationIds === []) {
            return [];
        }
        $retenues = [];
        $copies = EvaluationSubmission::query()->aSynchroniser()->ownedBy($apprenant)
            ->whereIn('evaluation_id', $evaluationIds)
            ->orderBy('id')
            ->get(['id', 'evaluation_id', 'status', 'note_sur_20']);
        foreach ($copies as $copie) {
            $deja = $retenues[$copie->evaluation_id] ?? null;
            if ($deja === null || $copie->status === 'corrige' || $deja->status !== 'corrige') {
                $retenues[$copie->evaluation_id] = $copie;
            }
        }

        return $retenues;
    }
}
