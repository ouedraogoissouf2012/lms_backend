<?php

declare(strict_types=1);

namespace App\Services\Activation;

use App\Enums\EtatDeLEnvoi;
use App\Models\ActivationToken;

/**
 * #1882 — écrit où en est l'envoi par courriel d'un lien, sur SON jeton (`activation_tokens.envoi`).
 *
 * Le seul écrivain de l'état : l'annonce pose `en_file`, la tâche d'envoi pose `envoye` ou `echec`. Une écriture
 * ciblée par la clé, sans charger le jeton, et sans rien d'autre que l'état et sa date : ni le lien, ni l'adresse.
 *
 * Un jeton sans identifiant (`null`) n'a rien à suivre : c'est une tâche mise en file avant #1882, qui envoie sans
 * état. Un jeton purgé entre-temps n'a plus d'état à porter : la mise à jour ne touche aucune ligne.
 */
final class SuiviDeLEnvoi
{
    public function poser(?int $jetonId, EtatDeLEnvoi $etat): void
    {
        if ($jetonId === null) {
            return;
        }

        ActivationToken::query()->whereKey($jetonId)->update([
            'envoi' => $etat->value,
            'envoi_le' => now(),
        ]);
    }

    /** #1883 : l'état de l'envoi d'un jeton, relu en base ; seuls l'identifiant et l'envoi sont lus. */
    public function lire(int $jetonId): ?ActivationToken
    {
        return ActivationToken::query()->select(['id', 'envoi', 'envoi_le'])->find($jetonId);
    }
}
