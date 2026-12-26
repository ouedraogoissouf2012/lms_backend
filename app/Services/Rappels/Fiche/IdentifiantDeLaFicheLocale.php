<?php

declare(strict_types=1);

namespace App\Services\Rappels\Fiche;

use App\Models\Seance;
use App\Services\Seances\SeanceIdentite;

/** École autonome : l'identifiant LOCAL, celui de `/lms/seances/{id}` ({@see SeanceIdentite::locale()}). */
final class IdentifiantDeLaFicheLocale implements IdentifiantDeLaFiche
{
    public function de(Seance $seance): int
    {
        return (int) $seance->id;
    }
}
