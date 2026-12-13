<?php

declare(strict_types=1);

namespace Tests\Feature\SchoolRegistration;

use App\Enums\EtatDeLEnvoi;
use App\Jobs\EnvoyerLeLienDActivation;
use App\Models\ActivationToken;
use App\Models\Institution;
use App\Models\SchoolRegistrationRequest;
use App\Models\User;
use App\Notifications\LienDActivationDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\CapturesWrittenLog;
use Tests\Concerns\TraiteUneDemandeDOuverture;
use Tests\TestCase;

/**
 * #1882 — l'état de l'envoi du lien d'activation est écrit sur SON jeton, et l'écran le lit.
 *
 *     validation (canal présent) → en_file → envoye (remis au service d'envoi)
 *                                         → echec   (dernier essai épuisé, ou titulaire / école introuvable)
 *
 * Sans canal de courriel, aucun envoi n'est posé : l'état reste `null`. Ni le lien ni l'adresse n'entrent dans
 * l'état ni au journal. Horloge figée : chaque date est comparée à la seconde. Vrai jeton (`asTenant`).
 */
final class LEtatDeLEnvoiDuLienEstSuiviTest extends TestCase
{
    use ActsAsTenantUser;
    use CapturesWrittenLog;
    use RefreshDatabase;
    use TraiteUneDemandeDOuverture;

    private const ADRESSE = 'titulaire@ecole-1882.test';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 09:00:00');
        Queue::fake();
    }

    public function test_la_validation_pose_en_file_sur_le_jeton_que_la_demande_designe(): void
    {
        $this->brancherLeCanal();
        $demande = $this->demande();

        $reponse = $this->valider($demande)->assertOk()
            ->assertJsonPath('data.activation_envoi', ['etat' => 'en_file', 'le' => now()->toIso8601String()])
            ->assertJsonPath('message', "École ouverte. Le lien d'activation est mis en file d'envoi vers ".self::ADRESSE
                .' ; gardez-le en secours : il ne sera plus affiché.');

        $jeton = $this->jetonDe($demande);
        self::assertSame(EtatDeLEnvoi::EnFile, $jeton->envoi);
        self::assertSame($jeton->id, $this->tacheDEnvoi()->jetonId, 'La tâche suit le jeton du lien remis au supradmin.');
        self::assertStringEndsWith($this->jetonEnClair($reponse->json('data.activation_url')), $this->tacheDEnvoi()->lien);
        self::assertSame(hash('sha256', $this->jetonEnClair($reponse->json('data.activation_url'))), $jeton->token_hash);
    }

    public function test_un_envoi_reussi_est_remis_au_service_d_envoi(): void
    {
        $this->brancherLeCanal();
        Notification::fake();
        $demande = $this->demande();
        $this->valider($demande)->assertOk();
        Carbon::setTestNow('2026-12-12 09:01:30');

        $this->executerLEnvoi();

        Notification::assertSentTimes(LienDActivationDuCompte::class, 1);
        $jeton = $this->jetonDe($demande);
        self::assertSame(EtatDeLEnvoi::Envoye, $jeton->envoi);
        self::assertSame(now()->toIso8601String(), $jeton->envoi_le?->toIso8601String(), 'La date de la transition.');
    }

    public function test_le_dernier_essai_epuise_passe_a_echec_sans_ecrire_ni_le_lien_ni_l_adresse(): void
    {
        $this->brancherLeCanal();
        $this->captureWrittenLog();
        $demande = $this->demande();
        $lien = (string) $this->valider($demande)->assertOk()->json('data.activation_url');
        Carbon::setTestNow('2026-12-12 09:06:00');

        $this->tacheDEnvoi()->failed(new RuntimeException('Relais SMTP indisponible'));

        $jeton = $this->jetonDe($demande);
        self::assertSame(EtatDeLEnvoi::Echec, $jeton->envoi);
        self::assertSame(now()->toIso8601String(), $jeton->envoi_le?->toIso8601String(), 'La date de la transition.');
        $this->assertNoWitnessWritten($lien, self::ADRESSE);
    }

    /** Avant #1882, ce cas finissait par un `return` muet : la tâche passait pour réussie, rien n'était parti. */
    public function test_une_ecole_disparue_avant_l_envoi_passe_a_echec_au_lieu_de_finir_en_silence(): void
    {
        $this->brancherLeCanal();
        Notification::fake();
        $demande = $this->demande();
        $this->valider($demande)->assertOk();
        Institution::query()->whereKey($demande->fresh()?->institution_id)->firstOrFail()->delete();

        $this->executerLEnvoi();

        Notification::assertNothingSent();
        self::assertSame(EtatDeLEnvoi::Echec, $this->jetonDe($demande)->envoi);
    }

    /**
     * Le titulaire n'est plus le destinataire : son compte est supprimé, ou rattaché depuis à une autre école. La tâche
     * ne le trouve plus (`whereKey` + `institution_id`, comptes supprimés exclus) : `echec`, et rien n'est envoyé.
     */
    #[DataProvider('titulairesIntrouvables')]
    public function test_un_titulaire_introuvable_passe_a_echec_au_lieu_de_finir_en_silence(string $cas): void
    {
        $this->brancherLeCanal();
        Notification::fake();
        $demande = $this->demande();
        $this->valider($demande)->assertOk();
        $titulaire = User::query()->withoutGlobalScope('institution')->whereKey($this->tacheDEnvoi()->titulaireId);
        match ($cas) {
            'supprime' => $titulaire->firstOrFail()->delete(),
            'autre_ecole' => $titulaire->update(['institution_id' => Institution::factory()->create()->getKey()]),
        };

        $this->executerLEnvoi();

        Notification::assertNothingSent();
        self::assertSame(EtatDeLEnvoi::Echec, $this->jetonDe($demande)->envoi);
    }

    /** @return array<string, array{string}> */
    public static function titulairesIntrouvables(): array
    {
        return ['compte supprimé' => ['supprime'], 'compte rattaché à une autre école' => ['autre_ecole']];
    }

    /** Une tâche mise en file avant #1882 n'a pas d'identifiant de jeton : elle envoie, sans écrire d'état. */
    public function test_une_tache_mise_en_file_avant_1882_envoie_sans_suivre(): void
    {
        $this->brancherLeCanal();
        Notification::fake();
        $demande = $this->demande();
        $this->valider($demande)->assertOk();
        $ancienne = $this->sansIdentifiantDeJeton($this->tacheDEnvoi());

        app()->call([$ancienne, 'handle']);

        Notification::assertSentTimes(LienDActivationDuCompte::class, 1);
        self::assertSame(EtatDeLEnvoi::EnFile, $this->jetonDe($demande)->envoi, 'Rien n\'est écrit sans identifiant.');
    }

    public function test_sans_canal_de_courriel_aucun_envoi_n_est_suivi_et_le_message_invite_a_transmettre(): void
    {
        config(['mail.default' => 'log', 'activation.url_front' => 'https://lms.test']);
        $demande = $this->demande();

        $this->valider($demande)->assertOk()
            ->assertJsonPath('data.activation_envoi', ['etat' => null, 'le' => null])
            ->assertJsonPath('message', "École ouverte. Transmettez le lien d'activation à son responsable : il ne sera plus affiché.");

        self::assertNull($this->jetonDe($demande)->envoi);
        Queue::assertNotPushed(EnvoyerLeLienDActivation::class);
    }

    private function demande(): SchoolRegistrationRequest
    {
        return SchoolRegistrationRequest::factory()->create(['email_demandeur' => self::ADRESSE, 'slug_souhaite' => 'ecole-1882']);
    }

    private function jetonDe(SchoolRegistrationRequest $demande): ActivationToken
    {
        $jeton = $demande->fresh()?->jetonDActivation;
        self::assertInstanceOf(ActivationToken::class, $jeton, 'La demande validée désigne le jeton de son lien.');

        return $jeton;
    }

    private function jetonEnClair(mixed $lien): string
    {
        self::assertIsString($lien);

        return substr($lien, (int) strrpos($lien, '/') + 1);
    }

    /**
     * La tâche telle que la file la rendrait d'une charge écrite avant #1882 : la propriété `jetonId` n'y est pas,
     * et `SerializesModels::__unserialize()` la laisse non initialisée. C'est le chemin réel de la file.
     */
    private function sansIdentifiantDeJeton(EnvoyerLeLienDActivation $tache): EnvoyerLeLienDActivation
    {
        $charge = $tache->__serialize();
        unset($charge['jetonId']);

        $ancienne = (new ReflectionClass(EnvoyerLeLienDActivation::class))->newInstanceWithoutConstructor();
        $ancienne->__unserialize($charge);

        return $ancienne;
    }
}
