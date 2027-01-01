<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2) : la période de formation d'une classe, et sa sous-période du jour.
 *
 * Elle n'existe que dans une école du LMS (`classes.training_session_id`, {@see LocalePeriodeDeLaClasse}). Dans une
 * école KLASSCI, elle vaut `null`, jamais fabriquée ({@see KlassciPeriodeDeLaClasse}). Les bornes sont des DATES du
 * calendrier de l'école (`Y-m-d`), pas des instants.
 */
interface PeriodeDeLaClasse
{
    /**
     * @return array{libelle: string, debut: string|null, fin: string|null, sous_periode: array{libelle: string, debut: string, fin: string}|null}|null
     */
    public function de(Classe $classe, CarbonInterface $aujourdhui): ?array;
}
