<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\EtatDeLEnvoi;
use App\Enums\InstitutionMode;
use App\Enums\RaisonDuLien;
use App\Jobs\EnvoyerLeLienDActivation;
use App\Models\ActivationToken;
use App\Notifications\LienDActivationDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\CreeUnCompteParLaGestion;
use Tests\TestCase;

/**
 * #1883 — un compte créé par l'école naît EN ATTENTE, sans mot de passe choisi par personne d'autre que lui, et
 * s'active par un lien.
 *
 * - Le lien part par la file, avec un texte adapté au rôle ; son envoi est suivi (#1882).
 * - Tant que le compte n'est pas activé, la connexion répond EXACTEMENT comme pour une adresse inconnue : rien ne
 *   révèle qu'un compte attend (décision du 12/12, contre le texte de l'issue).
 * - Le lien de SECOURS ne sort que sans canal de courriel, et seulement vers l'administration.
 *
 * Les deux types d'école : `POST /api/users` n'est borné par aucun mode (mesuré le 12/12). Vrai jeton (`asTenant`).
 */
final class LeCompteCreeSActiveParLienTest extends TestCase
{
    use ActsAsTenantUser;
    use CreeUnCompteParLaGestion;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
    }

    /** @return iterable<string, array{0: InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école du LMS' => [InstitutionMode::Standalone];
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
    }

    #[DataProvider('volets')]
    public function test_le_compte_nait_en_attente_et_son_lien_part_par_la_file(InstitutionMode $mode): void
    {
        $this->brancherLeCanal();
        Queue::fake();

        $this->creer($this->membre($this->ecole($mode), 'admin'), 'awa@ecole.test')->assertCreated()
            ->assertJsonPath('data.activation_en_attente', true)
            ->assertJsonPath('data.activation_envoyee_a', 'awa@ecole.test')
            ->assertJsonPath('data.activation_envoi.etat', EtatDeLEnvoi::EnFile->value)
            ->assertJsonPath('data.activation_url', null);

        $compte = $this->compte('awa@ecole.test');
        self::assertTrue($compte->activation_en_attente);
        $tache = $this->derniereTacheDEnvoi();
        self::assertSame($compte->id, $tache->titulaireId);
        self::assertSame(RaisonDuLien::CompteCree, $tache->raison);
        $jeton = ActivationToken::query()->findOrFail($tache->jetonId);
        self::assertSame($compte->id, $jeton->user_id, 'Le jeton suivi est celui du compte créé.');
    }

    public function test_le_courriel_nomme_le_role_et_l_ecole(): void
    {
        $this->brancherLeCanal();
        Queue::fake();
        Notification::fake();
        $this->creer($this->membre($this->ecole(), 'admin'), 'awa@ecole.test', 'enseignant')->assertCreated();

        app()->call([$this->derniereTacheDEnvoi(), 'handle']);

        Notification::assertSentTo($this->compte('awa@ecole.test'), LienDActivationDuCompte::class, function (LienDActivationDuCompte $courriel): bool {
            $message = $courriel->toMail($this->compte('awa@ecole.test'));

            return $message->subject === "Votre compte enseignant à l'école École Les Palmiers";
        });
    }

    /** Aucune énumération : le compte en attente et l'adresse inconnue rendent la même réponse, au caractère près. */
    public function test_un_compte_en_attente_ne_se_connecte_pas_et_rien_ne_le_distingue_d_une_adresse_inconnue(): void
    {
        Http::fake(['*' => Http::response(['success' => false, 'message' => 'Identifiants invalides'], 401)]);
        $this->creer($this->membre($this->ecole(), 'admin'), 'awa@ecole.test')->assertCreated();

        $enAttente = $this->anonyme()->postJson('/api/auth/login', ['username' => 'awa@ecole.test', 'password' => 'devine-1234']);
        $inconnue = $this->anonyme()->postJson('/api/auth/login', ['username' => 'personne@ecole.test', 'password' => 'devine-1234']);

        self::assertSame($inconnue->getStatusCode(), $enAttente->getStatusCode());
        self::assertSame($inconnue->json(), $enAttente->json());
        self::assertNotSame(200, $enAttente->getStatusCode());
    }

    public function test_le_lien_active_le_compte_qui_peut_alors_se_connecter(): void
    {
        $lien = $this->creer($this->membre($this->ecole(), 'admin'), 'awa@ecole.test')->assertCreated()->json('data.activation_url');

        $this->activer($lien)->assertOk();

        self::assertFalse($this->compte('awa@ecole.test')->activation_en_attente);
        $this->anonyme()->postJson('/api/auth/login', ['username' => 'awa@ecole.test', 'password' => 'MotDePasseSolide#2026'])
            ->assertOk();
    }

    public function test_le_lien_de_secours_ne_sort_que_sans_canal_et_vers_l_administration(): void
    {
        $ecole = $this->ecole();

        $this->creer($this->membre($ecole, 'coordinateur'), 'par.coordinateur@ecole.test')->assertCreated()
            ->assertJsonPath('data.activation_envoyee_a', null)
            ->assertJsonPath('data.activation_url', null);
        $this->creer($this->membre($ecole, 'admin'), 'par.admin@ecole.test')->assertCreated()
            ->assertJsonPath('data.activation_url', fn (mixed $url): bool => is_string($url) && str_starts_with($url, 'https://lms.test/activation/'));

        $this->brancherLeCanal();
        Queue::fake();
        $this->creer($this->membre($ecole, 'admin'), 'avec.canal@ecole.test')->assertCreated()
            ->assertJsonPath('data.activation_url', null);
    }

    public function test_un_mot_de_passe_defini_par_l_administration_sort_le_compte_de_l_attente(): void
    {
        $admin = $this->membre($this->ecole(), 'admin');
        $this->creer($admin, 'awa@ecole.test')->assertCreated();

        $this->asTenant($admin)->putJson("/api/users/{$this->compte('awa@ecole.test')->id}/password", [
            'password' => 'MotDePasseSolide#2026', 'password_confirmation' => 'MotDePasseSolide#2026',
        ])->assertOk();

        self::assertFalse($this->compte('awa@ecole.test')->activation_en_attente);
    }

    /** Une tâche mise en file avant #1883 n'a pas de raison : elle garde le texte du titulaire d'école. */
    public function test_une_tache_sans_raison_garde_le_texte_du_titulaire(): void
    {
        Notification::fake();
        $ecole = $this->ecole();
        $titulaire = $this->membre($ecole, 'superAdmin');

        app()->call([new EnvoyerLeLienDActivation($titulaire->id, $ecole->id, 'https://lms.test/activation/x'), 'handle']);

        Notification::assertSentTo($titulaire, LienDActivationDuCompte::class, static fn (LienDActivationDuCompte $courriel): bool => $courriel->toMail($titulaire)->subject === 'Votre école École Les Palmiers est ouverte');
    }
}
