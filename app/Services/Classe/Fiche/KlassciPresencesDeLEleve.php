<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\User;

/** École KLASSCI : aucune présence lisible par le LMS ({@see PresencesDeLEleve}). */
final class KlassciPresencesDeLEleve implements PresencesDeLEleve
{
    public function marques(User $eleve, array $seanceIds): ?array
    {
        return null;
    }

    public function marquesDesEleves(int $ecole, array $eleveIds, array $seanceIds): ?array
    {
        return null;
    }
}
