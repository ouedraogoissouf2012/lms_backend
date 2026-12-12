<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use App\Services\Activation\LienDActivationPrepare;

/**
 * #1883 — un compte et le lien d'activation qui vient de lui être remis : à la création, ou par « Renvoyer le lien ».
 *
 * `envoyeA` : l'adresse à laquelle le lien part par courriel, `null` s'il ne part pas (pas de canal, pas d'adresse).
 * Le lien lui-même ne sort de l'API qu'à une condition, décidée par le contrôleur : voir `LienDeSecours`.
 */
final class LienRemis
{
    public function __construct(
        public readonly User $compte,
        public readonly LienDActivationPrepare $lien,
        public readonly ?string $envoyeA,
    ) {}
}
