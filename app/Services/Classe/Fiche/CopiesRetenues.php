<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\EvaluationSubmission;

/**
 * frontend_lms#913 : la copie qu'on retient d'un élève pour une évaluation, parmi ses copies remises lues par `id`
 * croissant : une corrigée l'emporte sur une soumise, la plus récente sinon. La fiche de l'apprenant (F2, par
 * évaluation) et les chiffres du personnel (F4a, par évaluation et par élève) lisent cette seule règle.
 */
final class CopiesRetenues
{
    /**
     * @template TCle of array-key
     *
     * @param  iterable<EvaluationSubmission>  $copies  par `id` croissant
     * @param  callable(EvaluationSubmission): TCle  $cle
     * @return array<TCle, EvaluationSubmission>
     */
    public static function parCle(iterable $copies, callable $cle): array
    {
        $retenues = [];
        foreach ($copies as $copie) {
            $k = $cle($copie);
            $deja = $retenues[$k] ?? null;
            if ($deja === null || $copie->status === 'corrige' || $deja->status !== 'corrige') {
                $retenues[$k] = $copie;
            }
        }

        return $retenues;
    }
}
