<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Jobs\EnvoyerLeLienDActivation;
use App\Models\SchoolRegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Valider une demande d'ouverture d'école comme le supradmin de plateforme, et exécuter l'envoi du lien qu'elle a
 * mis en file (#1620, #1882). Vrai jeton (`asTenant`) : la classe qui l'utilise porte aussi `ActsAsTenantUser`.
 */
trait TraiteUneDemandeDOuverture
{
    /** Brevo, tel que le user le pose dans Dokploy. */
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

    /** @return TestResponse<Response> */
    private function valider(SchoolRegistrationRequest $demande): TestResponse
    {
        return $this->asTenant($this->supradmin())->postJson("/api/admin/school-requests/{$demande->getKey()}/validate");
    }

    private function supradmin(): User
    {
        return User::factory()->create(['institution_id' => null, 'role' => 'supradmin', 'klassci_token' => null]);
    }

    /** La tâche d'envoi mise en file par la validation (`Queue::fake()`), telle que la file la rendra. */
    private function tacheDEnvoi(): EnvoyerLeLienDActivation
    {
        $envoi = Queue::pushed(EnvoyerLeLienDActivation::class)->first();
        self::assertInstanceOf(EnvoyerLeLienDActivation::class, $envoi);

        return $envoi;
    }

    private function executerLEnvoi(): void
    {
        app()->call([$this->tacheDEnvoi(), 'handle']);
    }
}
