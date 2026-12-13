<?php

declare(strict_types=1);

namespace App\Services\Activation;

/**
 * #1883 — un lien d'activation prêt à remettre : le jeton qui suit son envoi (#1882) et l'URL complète.
 *
 * L'URL porte le jeton EN CLAIR : elle n'existe qu'en mémoire, le temps de la réponse et de la tâche d'envoi
 * (chiffrée). Elle n'est stockée nulle part.
 */
final class LienDActivationPrepare
{
    public function __construct(
        public readonly int $jetonId,
        public readonly string $url,
    ) {}
}
