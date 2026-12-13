<?php

declare(strict_types=1);

namespace Tests\Feature\SchoolRegistration;

use App\Models\Institution;
use App\Models\User;
use App\Services\Activation\ActivationTokenService;
use App\Services\Activation\UsageDuJeton;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1883 — l'aperçu de la page d'activation : `POST /api/activation/apercu`, jeton dans le CORPS.
 *
 * Il rend l'école et le rôle du compte que le lien ouvre, SANS consommer le jeton. Un jeton inconnu, consommé ou
 * périmé rend le même 410, statut et corps, que l'activation elle-même : l'aperçu ne révèle rien de plus. Son seau
 * de débit est le sien : lire l'aperçu ne coûte pas un essai d'activation.
 */
final class LApercuDActivationTest extends TestCase
{
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/activation/apercu';

    private const MOT_DE_PASSE = 'MotDePasseSolide#2026';

    public function test_l_apercu_rend_l_ecole_et_le_role_sans_consommer_le_jeton(): void
    {
        $ecole = Institution::factory()->create(['name' => 'Collège Les Palmiers']);
        $jeton = $this->jetonPour($this->compte($ecole, 'enseignant'));

        $reponse = $this->apercu($jeton)->assertOk();

        $reponse->assertExactJson(['success' => true, 'data' => ['ecole' => 'Collège Les Palmiers', 'role' => 'enseignant']]);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
        $this->activer($jeton)->assertOk();
    }

    public function test_un_jeton_consomme_perime_ou_inconnu_rend_le_meme_410_que_l_activation(): void
    {
        $ecole = Institution::factory()->create();
        $consomme = $this->jetonPour($this->compte($ecole, 'etudiant'));
        $this->activer($consomme)->assertOk();
        $perime = $this->jetonPour($this->compte($ecole, 'etudiant'));
        Carbon::setTestNow(now()->addDays(8));

        $inconnu = $this->apercu(str_repeat('x', 64))->assertStatus(410);

        $this->assertMatchesOpenApiResponse($inconnu, self::CHEMIN, 'post');
        self::assertSame($inconnu->getContent(), $this->apercu($consomme)->assertStatus(410)->getContent());
        self::assertSame($inconnu->getContent(), $this->apercu($perime)->assertStatus(410)->getContent());
        self::assertSame($inconnu->getContent(), $this->activer(str_repeat('x', 64))->assertStatus(410)->getContent());
    }

    public function test_le_jeton_ne_passe_jamais_par_l_url(): void
    {
        $this->postJson('/api'.self::CHEMIN.'?token='.str_repeat('a', 64))->assertStatus(422);
        $this->getJson('/api'.self::CHEMIN)->assertStatus(405);
    }

    public function test_l_apercu_a_son_propre_seau_de_debit(): void
    {
        foreach (range(1, 10) as $essai) {
            $this->apercu(str_repeat('x', 64))->assertStatus(410);
        }

        $this->apercu(str_repeat('x', 64))->assertStatus(429);
        $this->activer(str_repeat('x', 64))->assertStatus(410);
    }

    private function compte(Institution $ecole, string $role): User
    {
        return User::factory()->create(['institution_id' => $ecole->id, 'role' => $role, 'activation_en_attente' => true]);
    }

    private function jetonPour(User $compte): string
    {
        return app(ActivationTokenService::class)->emettre($compte, UsageDuJeton::Activation)->clair;
    }

    /** @return TestResponse<Response> */
    private function apercu(string $jeton): TestResponse
    {
        return $this->postJson('/api'.self::CHEMIN, ['token' => $jeton]);
    }

    /** @return TestResponse<Response> */
    private function activer(string $jeton): TestResponse
    {
        return $this->postJson('/api/activation', [
            'token' => $jeton, 'password' => self::MOT_DE_PASSE, 'password_confirmation' => self::MOT_DE_PASSE,
        ]);
    }
}
