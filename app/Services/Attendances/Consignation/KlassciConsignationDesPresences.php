<?php

declare(strict_types=1);

namespace App\Services\Attendances\Consignation;

use App\Models\Seance;

/**
 * École créée depuis KLASSCI : la présence s'y tient dans KLASSCI, le LMS n'en écrit aucune seconde vérité (#673).
 * Le calcul reste indicatif, dans la liste des participants (#1885 lot 1). Rien n'est écrit, pas même la date de
 * consignation : la séance reste telle que KLASSCI la laisse.
 */
final class KlassciConsignationDesPresences implements ConsignationDesPresences
{
    public function consigner(Seance $seance): int
    {
        return 0;
    }
}
