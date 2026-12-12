<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\RaisonDuLien;
use App\Jobs\EnvoyerLeLienDActivation;
use App\Jobs\EnvoyerLeLienDeReinitialisation;
use App\Models\ActivationToken;
use App\Notifications\LienDeReinitialisationDuMotDePasse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\CreeUnCompteParLaGestion;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1883 — « Renvoyer le lien d'activation » (`POST /api/users/{user}/activation-link`) et « Mot de passe oublié » sur
 * un compte en attente.
 *
 * - Un nouveau lien INVALIDE l'ancien : le lien égaré rend 410.
 * - Un compte déjà actif : 409. Un lien émis il y a moins de deux minutes : 429. Un compte d'une autre école : 404.
 * - « Mot de passe oublié » sur un compte en attente émet un lien d'ACTIVATION, pas de réinitialisation.
 *
 * Horloge figée ; vrai jeton (`asTenant`).
 */
final class RenvoyerLeLienDActivationTest extends TestCase
{
    use ActsAsTenantUser;
    use CreeUnCompteParLaGestion;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/users/{user}/activation-link';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Carbon::setTestNow('2026-12-12 09:00:00');
    }

    public function test_un_nouveau_lien_invalide_l_ancien(): void
    {
        $admin = $this->membre($this->ecole(), 'admin');
        $ancien = $this->creer($admin, 'awa@ecole.test')->assertCreated()->json('data.activation_url');
        Carbon::setTestNow('2026-12-12 09:03:00');

        $nouveau = $this->renvoyer($admin, $this->compte('awa@ecole.test'))->assertOk()
            ->assertJsonPath('data.activation_en_attente', true)
            ->json('data.activation_url');

        self::assertNotSame($ancien, $nouveau);
        $this->activer($ancien)->assertStatus(410);
        $this->activer($nouveau)->assertOk();
    }

    public function test_avec_le_canal_le_nouveau_lien_part_et_son_envoi_est_suivi(): void
    {
        $this->brancherLeCanal();
        Queue::fake();
        $admin = $this->membre($this->ecole(), 'admin');
        $this->creer($admin, 'awa@ecole.test')->assertCreated();
        Carbon::setTestNow('2026-12-12 09:03:00');

        $reponse = $this->renvoyer($admin, $this->compte('awa@ecole.test'))->assertOk()
            ->assertJsonPath('data.activation_envoyee_a', 'awa@ecole.test')
            ->assertJsonPath('data.activation_envoi', ['etat' => 'en_file', 'le' => now()->toIso8601String()])
            ->assertJsonPath('data.activation_url', null);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');

        Queue::assertPushed(EnvoyerLeLienDActivation::class, 2);
        self::assertSame(RaisonDuLien::CompteCree, $this->derniereTacheDEnvoi()->raison);
    }

    public function test_un_compte_deja_actif_n_a_plus_de_lien(): void
    {
        $admin = $this->membre($this->ecole(), 'admin');
        $this->activer($this->creer($admin, 'awa@ecole.test')->json('data.activation_url'))->assertOk();
        Carbon::setTestNow('2026-12-12 09:03:00');

        $reponse = $this->renvoyer($admin, $this->compte('awa@ecole.test'))->assertStatus(409)
            ->assertJsonPath('reason', 'account_already_active');
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
    }

    /** La boîte de la personne est protégée : un acteur ne peut pas l'inonder, même sous sa propre limite. */
    public function test_un_renvoi_trop_tot_est_refuse(): void
    {
        $admin = $this->membre($this->ecole(), 'admin');
        $this->creer($admin, 'awa@ecole.test')->assertCreated();
        $jetons = ActivationToken::query()->count();

        $this->renvoyer($admin, $this->compte('awa@ecole.test'))->assertStatus(429)
            ->assertJsonPath('reason', 'activation_link_recently_sent');

        self::assertSame($jetons, ActivationToken::query()->count(), 'Aucun jeton émis.');
    }

    /**
     * 404, pas 403 : `ResolveInstitution` (middleware global, `bootstrap/app.php:68-71`) pose l'école du jeton AVANT la
     * liaison de route ; le scope `institution` de `User` (`BelongsToInstitution.php:79-97`) rend alors la cible
     * introuvable. Même contrat que `PUT /users/{user}` (`GererUnCompteSuitLaSpecTest`).
     */
    public function test_un_compte_d_une_autre_ecole_est_introuvable(): void
    {
        $autre = $this->ecole();
        $this->creer($this->membre($autre, 'admin'), 'ailleurs@ecole.test')->assertCreated();
        Carbon::setTestNow('2026-12-12 09:03:00');

        $reponse = $this->renvoyer($this->membre($this->ecole(), 'admin'), $this->compte('ailleurs@ecole.test'))->assertNotFound();

        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
        self::assertSame(1, ActivationToken::query()->count(), 'Aucun jeton émis pour un compte d\'une autre école.');
    }

    public function test_un_enseignant_ne_renvoie_pas_de_lien(): void
    {
        $ecole = $this->ecole();
        $this->creer($this->membre($ecole, 'admin'), 'awa@ecole.test')->assertCreated();
        Carbon::setTestNow('2026-12-12 09:03:00');

        $this->renvoyer($this->membre($ecole, 'enseignant'), $this->compte('awa@ecole.test'))->assertForbidden();
    }

    public function test_mot_de_passe_oublie_sur_un_compte_en_attente_emet_un_lien_d_activation(): void
    {
        $this->brancherLeCanal();
        Queue::fake();
        Notification::fake();
        $ecole = $this->ecole();
        $this->creer($this->membre($ecole, 'admin'), 'awa@ecole.test')->assertCreated();
        $premier = $this->derniereTacheDEnvoi();
        Carbon::setTestNow('2026-12-12 09:03:00');

        app()->call([new EnvoyerLeLienDeReinitialisation('awa@ecole.test', $ecole->id), 'handle']);

        Notification::assertNotSentTo($this->compte('awa@ecole.test'), LienDeReinitialisationDuMotDePasse::class);
        $second = $this->derniereTacheDEnvoi();
        self::assertNotSame($premier->jetonId, $second->jetonId, 'Un nouveau jeton.');
        self::assertSame(RaisonDuLien::CompteCree, $second->raison);
        self::assertNotNull(ActivationToken::query()->findOrFail($premier->jetonId)->consumed_at, 'L\'ancien lien ne vaut plus.');
    }
}
