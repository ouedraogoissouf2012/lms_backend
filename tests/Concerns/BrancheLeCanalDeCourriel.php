<?php

declare(strict_types=1);

namespace Tests\Concerns;

/**
 * Le canal de courriel de la production (Brevo, tel que le user le pose dans Dokploy) : `CanalDeCourriel::estDisponible()`
 * devient vrai, et les liens d'activation partent par la file (#1620, #1882, #1883).
 */
trait BrancheLeCanalDeCourriel
{
    private function brancherLeCanal(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp-relay.brevo.com',
            'mail.mailers.smtp.username' => 'compte@brevo.test',
            'mail.from.address' => 'ne-pas-repondre@lms.test',
            'activation.url_front' => 'https://lms.test',
        ]);
    }
}
