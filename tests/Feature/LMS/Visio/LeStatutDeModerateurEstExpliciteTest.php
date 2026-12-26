<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Enums\ConsentPurpose;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use App\Services\Visio\Recording\RecordingConsentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsVisioSeance;
use Tests\TestCase;

/**
 * front#903, lms#1926 — `is_moderator` dit au client s'il modère la salle, de la SEULE source du claim
 * `context.user.moderator` du jeton (`StatutDeModerateur`).
 *
 * #1926 (décision du user, 24/12) : la gestion est traitée comme un apprenant. Sans Captation, un coordinateur ou un
 * admin entre en `member` ; la modération des micros que le client de l'enseignant active pendant l'enregistrement
 * le coupe alors comme un apprenant (un modérateur, lui, se rallume toujours : jicofo, JitsiMeetConferenceImpl.java
 * :1647). Avec sa Captation, il modère et peut parler. L'enseignant propriétaire modère, consentement ou non ;
 * l'élève ne modère jamais.
 *
 * LIMITE DÉCLARÉE : la Captation est lue à l'entrée (`join`) ; un changement en cours de séance prend effet à l'entrée
 * suivante. Deux volets (école KLASSCI, école autonome), vrai jeton porteur (`asTenant`), les deux branches de
 * l'entrée (jeton émis, Jitsi non configuré).
 */
final class LeStatutDeModerateurEstExpliciteTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsVisioSeance;
    use RefreshDatabase;

    /** Valeur fictive, et son nom le dit : le contrat de NoHardcodedSecretsTest. */
    private const SECRET = 'secret-de-test-jamais-utilise-en-production';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        Queue::fake();
        Config::set('services.visio.jitsi.app_id', 'lms-klassci');
        Config::set('services.visio.jitsi.app_secret', self::SECRET);
        Config::set('services.visio.jitsi.audience', 'visio-klassci');
        Config::set('services.visio.jitsi.domain', 'visio.klassci.test');
    }

    /** @return iterable<string, array{0: bool, 1: string, 2: bool, 3: bool}> */
    public static function entrants(): iterable
    {
        foreach ([false => 'école KLASSCI', true => 'école autonome'] as $autonome => $volet) {
            $autonome = (bool) $autonome;
            yield "enseignant propriétaire sans Captation, {$volet}" => [$autonome, 'enseignant', false, true];
            yield "coordinateur avec Captation, {$volet}" => [$autonome, 'coordinateur', true, true];
            yield "coordinateur sans Captation, {$volet}" => [$autonome, 'coordinateur', false, false];
            yield "admin avec Captation, {$volet}" => [$autonome, 'admin', true, true];
            yield "admin sans Captation, {$volet}" => [$autonome, 'admin', false, false];
            yield "élève inscrit avec Captation, {$volet}" => [$autonome, 'eleve', true, false];
        }
    }

    /** Jeton émis : le statut rendu au client est exactement le claim que prosody lit. */
    #[DataProvider('entrants')]
    public function test_le_statut_rendu_est_le_claim_du_jeton(bool $autonome, string $entrant, bool $captation, bool $modere): void
    {
        $reponse = $this->entrer($autonome, $entrant, $captation)->assertOk()->assertJsonPath('data.visio_token_available', true);

        self::assertSame($modere, $reponse->json('data.is_moderator'), 'statut rendu au client');
        self::assertSame($modere ? 'true' : 'false', $this->claimModerateur((string) $reponse->json('data.visio_token')), 'claim du jeton');
    }

    /** Jitsi non configuré : aucun jeton, mais le même statut, de la même source. */
    #[DataProvider('entrants')]
    public function test_sans_jeton_le_statut_garde_sa_source(bool $autonome, string $entrant, bool $captation, bool $modere): void
    {
        Config::set('services.visio.jitsi.app_secret', null);

        $reponse = $this->entrer($autonome, $entrant, $captation)->assertOk()
            ->assertJsonPath('data.visio_token', null)
            ->assertJsonPath('data.visio_token_available', false);

        self::assertSame($modere, $reponse->json('data.is_moderator'));
    }

    /** Deux questions, deux drapeaux : la gestion qui a consenti modère sans pouvoir lancer l'enregistrement (#1918). */
    public function test_le_coordinateur_avec_captation_modere_sans_droit_d_enregistrer(): void
    {
        $reponse = $this->entrer(false, 'coordinateur', true)->assertOk();

        self::assertTrue($reponse->json('data.is_moderator'));
        self::assertFalse($reponse->json('data.can_manage_recording'));
    }

    /** La dernière décision fait foi : une Captation accordée puis retirée ne fait plus modérateur. */
    public function test_une_captation_retiree_ne_fait_plus_moderateur(): void
    {
        $reponse = $this->entrer(true, 'coordinateur', true, retiree: true)->assertOk();

        self::assertFalse($reponse->json('data.is_moderator'));
        self::assertSame('false', $this->claimModerateur((string) $reponse->json('data.visio_token')));
    }

    /**
     * La séance et le compte qui y entre, sa Captation déposée comme la fenêtre le fait (`POST /visio/consent`, sans
     * séance). École KLASSCI : la séance porte la classe et l'enseignant KLASSCI. École autonome : la séance porte sa
     * classe locale, et son auteur en est l'enseignant.
     *
     * @return TestResponse<Response>
     */
    private function entrer(bool $autonome, string $entrant, bool $captation, bool $retiree = false): TestResponse
    {
        $ecole = $this->ecole($autonome);
        $classe = Classe::factory()->create([
            'institution_id' => $ecole->id,
            'klassci_id' => $autonome ? null : self::CLASSE_KLASSCI,
        ]);
        $auteur = $autonome ? $this->compte($ecole, 'enseignant') : null;
        $seance = $this->visio($ecole, $auteur, $autonome ? ['classe_id' => $classe->id] : []);

        $compte = match ($entrant) {
            'enseignant' => $auteur ?? $this->enseignantDeLaSeance($ecole),
            'eleve' => $this->eleveDe($ecole, $classe),
            default => $this->compte($ecole, $entrant),
        };
        $this->consentir($compte, $captation);
        if ($retiree) {
            $this->consentir($compte, false);
        }

        return $this->asTenant($compte)->postJson("/api/lms/seances/{$seance->id}/join");
    }

    private function consentir(User $compte, bool $captation): void
    {
        app(RecordingConsentGuard::class)->record($compte, $compte, ConsentPurpose::Capture, $captation, null, ['origine' => 'test-1926']);
    }

    private function eleveDe(Institution $ecole, Classe $classe): User
    {
        $eleve = $this->compte($ecole, 'etudiant');
        $classe->etudiants()->attach($eleve->id, ['statut' => 'actif']);

        return $eleve;
    }

    /** Le claim d'un jeton dont la signature tient : sans elle, prosody le rejetterait sans message. */
    private function claimModerateur(string $jeton): mixed
    {
        $parties = explode('.', $jeton);
        self::assertCount(3, $parties, "Jeton mal formé : {$jeton}");

        $hmac = hash_hmac('sha256', $parties[0].'.'.$parties[1], self::SECRET, true);
        self::assertSame(rtrim(strtr(base64_encode($hmac), '+/', '-_'), '='), $parties[2], 'Signature invalide.');

        $claims = json_decode((string) base64_decode(strtr($parties[1], '-_', '+/'), true), true);
        self::assertIsArray($claims);

        return data_get($claims, 'context.user.moderator');
    }
}
