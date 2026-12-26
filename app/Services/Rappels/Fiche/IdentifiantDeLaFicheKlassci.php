<?php

declare(strict_types=1);

namespace App\Services\Rappels\Fiche;

use App\Models\Seance;
use App\Services\Seances\SeanceIdentite;

/** École KLASSCI : l'identifiant KLASSCI du miroir, celui que ses écrans emploient ({@see SeanceIdentite::klassci()}). */
final class IdentifiantDeLaFicheKlassci implements IdentifiantDeLaFiche
{
    public function de(Seance $seance): int
    {
        return SeanceIdentite::klassci($seance)->id;
    }
}
