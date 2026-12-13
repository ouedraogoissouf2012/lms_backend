<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * #1882 — où en est l'envoi par courriel d'UN lien (un jeton d'activation = un lien = un envoi).
 *
 *     en_file ──tâche réussie──▶ envoye
 *             └─dernier essai, ou destinataire introuvable──▶ echec
 *
 * `envoye` veut dire « remis au service d'envoi » : le relais SMTP a accepté le courriel. Le LMS ne sait pas s'il
 * est arrivé dans la boîte du destinataire, et ne le prétend pas.
 *
 * L'absence d'état (`null` en base) veut dire qu'aucun envoi n'a été posé : pas de canal de courriel, et le lien a
 * été remis à la main.
 */
enum EtatDeLEnvoi: string
{
    case EnFile = 'en_file';
    case Envoye = 'envoye';
    case Echec = 'echec';
}
