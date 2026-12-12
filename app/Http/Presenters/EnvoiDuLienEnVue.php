<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\ActivationToken;

/**
 * #1882 — où en est l'envoi par courriel d'un lien d'activation, tel que l'écran le lit.
 *
 * `{etat, le}`, clés toujours présentes :
 * - `etat` : `en_file` | `envoye` | `echec`, ou `null` quand aucun envoi n'a été posé (pas de canal de courriel,
 *   lien remis à la main) ou que la demande n'a pas de lien (en attente, refusée) ;
 * - `envoye` = remis au service d'envoi, qui l'a accepté. Pas « reçu » : le LMS ne le sait pas ;
 * - `le` : la date de la dernière transition, ISO 8601, ou `null`.
 *
 * Ni le lien ni l'adresse : seulement l'état.
 */
final class EnvoiDuLienEnVue
{
    /** @return array{etat: string|null, le: string|null} */
    public static function de(?ActivationToken $jeton): array
    {
        return [
            'etat' => $jeton?->envoi?->value,
            'le' => $jeton?->envoi_le?->toIso8601String(),
        ];
    }
}
