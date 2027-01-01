<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2) : les séances d'une classe sur une plage, lues sur le miroir local, sans appel KLASSCI.
 * Le volet désigne la classe autrement : `classe_id` dans une école du LMS ({@see LocalesSeancesDeLaClasse}),
 * `klassci_classe_id` dans une école KLASSCI ({@see KlassciSeancesDeLaClasse}).
 *
 * Toutes deux : actives, non archivées, non supprimées, de l'établissement de la classe (borné explicitement),
 * par début puis id.
 */
interface SeancesDeLaClasse
{
    /** @return list<SeanceDuProgramme> */
    public function dans(Classe $classe, CarbonInterface $du, CarbonInterface $au): array;
}
