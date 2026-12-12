<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\InstitutionMode;
use App\Jobs\EnvoyerLeLienDActivation;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * La gestion d'une école crée un compte sans mot de passe, et la personne l'active par son lien (#1883). Vrai jeton
 * (`asTenant`) : la classe qui l'utilise porte aussi `ActsAsTenantUser`.
 */
trait CreeUnCompteParLaGestion
{
    use BrancheLeCanalDeCourriel;

    private function ecole(InstitutionMode $mode = InstitutionMode::Standalone): Institution
    {
        return Institution::factory()->create(['mode' => $mode, 'name' => 'École Les Palmiers']);
    }

    private function membre(Institution $ecole, string $role): User
    {
        return User::factory()->for($ecole)->create(['role' => $role, 'last_klassci_sync' => now()]);
    }

    /** @return TestResponse<Response> */
    private function creer(User $gestion, string $email, string $role = 'etudiant'): TestResponse
    {
        return $this->asTenant($gestion)->postJson('/api/users', ['name' => 'Awa Traoré', 'email' => $email, 'role' => $role]);
    }

    /** @return TestResponse<Response> */
    private function renvoyer(User $gestion, User $compte): TestResponse
    {
        return $this->asTenant($gestion)->postJson("/api/users/{$compte->id}/activation-link");
    }

    /** @return TestResponse<Response> */
    private function activer(mixed $lien, string $motDePasse = 'MotDePasseSolide#2026'): TestResponse
    {
        self::assertIsString($lien, 'Un lien d\'activation était attendu.');
        $this->anonyme();

        return $this->postJson('/api/activation', [
            'token' => substr($lien, (int) strrpos($lien, '/') + 1),
            'password' => $motDePasse, 'password_confirmation' => $motDePasse,
        ]);
    }

    private function compte(string $email): User
    {
        return User::query()->withoutGlobalScopes()->where('email', $email)->firstOrFail();
    }

    private function derniereTacheDEnvoi(): EnvoyerLeLienDActivation
    {
        $envoi = Queue::pushed(EnvoyerLeLienDActivation::class)->last();
        self::assertInstanceOf(EnvoyerLeLienDActivation::class, $envoi);

        return $envoi;
    }
}
