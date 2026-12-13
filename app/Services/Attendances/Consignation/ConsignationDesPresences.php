<?php

declare(strict_types=1);

namespace App\Services\Attendances\Consignation;

use App\Models\Seance;

/**
 * #1885 lot 2 — écrire les présences calculées d'une séance terminée, que l'enseignant ait fait l'appel ou non :
 * les rapports et le tableau de bord n'attendent pas l'appel (ARRÊT 1 validé le 13/12).
 *
 * Nommé par ce qu'il fait, jamais par le mode. Une école créée depuis le LMS écrit
 * ({@see LocalConsignationDesPresences}). Une école KLASSCI n'écrit rien ({@see KlassciConsignationDesPresences}) :
 * l'appel s'y fait dans KLASSCI, et deux sources écrivant la même présence est la cause racine de #673.
 *
 * La finalisation choisit la source par l'école de la SÉANCE (`RosterAuthorityFactory::sourceForInstitution`) : un
 * job n'entre pas le tenant.
 */
interface ConsignationDesPresences
{
    /** @return int le nombre de marques écrites (0 si rien n'est à écrire, ou déjà écrit) */
    public function consigner(Seance $seance): int;
}
