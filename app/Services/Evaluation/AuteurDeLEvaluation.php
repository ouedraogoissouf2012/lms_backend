<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use App\Models\Evaluation;
use App\Models\User;

/**
 * Qui est l'auteur d'une évaluation (frontend_lms#913, F4a, extrait de `ChecksEvaluationOwnership`) : l'auteur local
 * (`enseignant_id`, écrit à chaque création depuis D72), ou, pour une ligne d'avant D72, l'identité KLASSCI. Une
 * identité NULL ne vaut jamais propriété, d'un côté comme de l'autre.
 *
 * Le contrôle d'écriture d'une évaluation et les chiffres de la fiche de classe lisent cette seule règle. Ses deux
 * copies en requête (`ReclamationsDeNotes::evaluationsDe`, `TeacherOwnershipScope::applyToEvaluations`) sont
 * tracées dans une issue à part.
 */
final class AuteurDeLEvaluation
{
    public static function est(Evaluation $evaluation, User $compte): bool
    {
        if (is_int($compte->getKey()) && $evaluation->enseignant_id === $compte->getKey()) {
            return true;
        }

        $identite = $compte->klassci_enseignant_id;

        return $identite !== null && $evaluation->klassci_enseignant_id === $identite;
    }
}
