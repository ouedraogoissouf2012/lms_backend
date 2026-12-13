<?php

declare(strict_types=1);

namespace App\Services\Activation;

/**
 * Un jeton qui vient d'être émis : son identifiant en base et son CLAIR (#1882).
 *
 * Le clair n'existe qu'ici, en mémoire, le temps de bâtir le lien : la base n'en garde que l'empreinte
 * (`ActivationTokenService`). L'identifiant, lui, désigne la ligne qui suit l'envoi de CE lien
 * (`activation_tokens.envoi`). Sans lui, la tâche d'envoi ne saurait pas quel état écrire, et le « dernier
 * jeton » du compte peut être celui d'une réinitialisation.
 */
final class JetonEmis
{
    public function __construct(
        public readonly int $id,
        public readonly string $clair,
    ) {}
}
