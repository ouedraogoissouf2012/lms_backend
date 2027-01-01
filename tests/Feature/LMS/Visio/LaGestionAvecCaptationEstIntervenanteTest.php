<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Enums\ConsentPurpose;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Visio\Recording\RecordingConsentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsVisioSeance;
use Tests\TestCase;

/**
 * lms#1926 — la gestion qui a accordé sa Captation garde son rôle de modératrice, donc peut parler pendant
 * l'enregistrement : elle y est consignée comme INTERVENANTE (`seance_recording_intervenants`). Ses retraits de
 * Diffusion ou de Réutilisation comptent alors comme ceux d'un intervenant (`ReglesDesEnregistrements`, #1922).
 *
 * Deux moments : au démarrage de l'enregistrement, pour la gestion déjà connectée ; à l'entrée (`join`) pendant un
 * enregistrement. La gestion sans Captation n'est jamais consignée : elle entre en `member`, coupée comme un
 * apprenant. Un apprenant n'est consigné que par « Donner la parole » (#1922), jamais d'office.
 *
 * Donner la parole (`POST …/recording/intervenants`) est un pouvoir de modération : il suit le même statut que le
 * claim `moderator`. La gestion sans Captation est refusée (403, `moderateur_sans_captation`). Deux volets, vrai
 * jeton porteur.
 */
final class LaGestionAvecCaptationEstIntervenanteTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsVisioSeance;
    use RefreshDatabase;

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

    /** @return iterable<string, array{0: bool}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => [false];
        yield 'école autonome' => [true];
    }

    /** Au démarrage : la gestion connectée AVEC Captation est consignée, et elle seule. */
    #[DataProvider('volets')]
    public function test_au_demarrage_la_gestion_connectee_avec_captation_est_intervenante(bool $autonome): void
    {
        [$ecole, $seance, $enseignant] = $this->seanceEtEnseignant($autonome);
        $coordinateur = $this->entre($seance, $this->compteAvec($ecole, 'coordinateur', true));
        $this->entre($seance, $this->compteAvec($ecole, 'admin', false));

        $this->demarrer($seance, $enseignant);

        self::assertSame([$coordinateur->id], $this->intervenants($seance));
    }

    /** À l'entrée pendant un enregistrement : la gestion AVEC Captation est consignée, celle sans ne l'est pas. */
    #[DataProvider('volets')]
    public function test_a_l_entree_pendant_l_enregistrement_la_gestion_avec_captation_est_intervenante(bool $autonome): void
    {
        [$ecole, $seance, $enseignant] = $this->seanceEtEnseignant($autonome);
        $this->demarrer($seance, $enseignant);

        $admin = $this->entre($seance, $this->compteAvec($ecole, 'admin', true));
        $this->entre($seance, $this->compteAvec($ecole, 'coordinateur', false));

        self::assertSame([$admin->id], $this->intervenants($seance));
    }

    /** Hors enregistrement, une entrée ne consigne rien : il n'y a aucun enregistrement à qui la rattacher. */
    public function test_hors_enregistrement_l_entree_ne_consigne_rien(): void
    {
        [$ecole, $seance] = $this->seanceEtEnseignant(true);

        $this->entre($seance, $this->compteAvec($ecole, 'coordinateur', true));

        self::assertSame(0, DB::table('seance_recording_intervenants')->count());
    }

    /** L'enseignant qui lance l'enregistrement n'en est pas intervenant : il en est le lanceur (#1917). */
    public function test_le_lanceur_n_est_pas_consigne_comme_intervenant(): void
    {
        [, $seance, $enseignant] = $this->seanceEtEnseignant(false);
        $this->entre($seance, $enseignant);

        $this->demarrer($seance, $enseignant);

        self::assertSame([], $this->intervenants($seance));
    }

    /**
     * Donner la parole est un pouvoir de modération : il suit le même statut que le claim `moderator`
     * (`StatutDeModerateur`). La gestion sans Captation est refusée, avec son motif ; personne n'est consigné.
     */
    #[DataProvider('volets')]
    public function test_la_gestion_sans_captation_ne_donne_pas_la_parole(bool $autonome): void
    {
        [$ecole, $seance, $enseignant] = $this->seanceEtEnseignant($autonome);
        $apprenant = $this->apprenantQuiPeutParler($ecole, $seance);
        $this->demarrer($seance, $enseignant);

        $this->asTenant($this->compteAvec($ecole, 'coordinateur', false))
            ->postJson("/api/lms/seances/{$seance->id}/recording/intervenants", ['user_id' => $apprenant->id])
            ->assertForbidden()
            ->assertJsonPath('reason', 'moderateur_sans_captation');

        self::assertSame([], $this->intervenants($seance));
    }

    /** La gestion avec sa Captation modère : elle donne la parole, et l'apprenant est consigné par elle. */
    #[DataProvider('volets')]
    public function test_la_gestion_avec_captation_donne_la_parole(bool $autonome): void
    {
        [$ecole, $seance, $enseignant] = $this->seanceEtEnseignant($autonome);
        $apprenant = $this->apprenantQuiPeutParler($ecole, $seance);
        $this->demarrer($seance, $enseignant);
        $admin = $this->compteAvec($ecole, 'admin', true);

        $this->asTenant($admin)
            ->postJson("/api/lms/seances/{$seance->id}/recording/intervenants", ['user_id' => $apprenant->id])
            ->assertCreated();

        self::assertSame([$apprenant->id], $this->intervenants($seance));
        self::assertSame($admin->id, (int) DB::table('seance_recording_intervenants')->value('granted_by_user_id'));
    }

    /** Un élève connecté à la visio, qui a accordé sa Captation et sa Diffusion. */
    private function apprenantQuiPeutParler(Institution $ecole, Seance $seance): User
    {
        $apprenant = $this->compteAvec($ecole, 'etudiant', true);
        app(RecordingConsentGuard::class)->record($apprenant, $apprenant, ConsentPurpose::Diffusion, true, null, ['origine' => 'test-1926']);
        ESBTPAttendance::query()->create([
            'seance_id' => $seance->id,
            'user_id' => $apprenant->id,
            'institution_id' => $ecole->id,
            'joined_at' => now(),
            'last_seen_at' => now(),
            'status' => 'connected',
            'is_observer' => false,
        ]);

        return $apprenant;
    }

    /** @return array{0: Institution, 1: Seance, 2: User} */
    private function seanceEtEnseignant(bool $autonome): array
    {
        $ecole = $this->ecole($autonome);
        $enseignant = $autonome ? $this->compte($ecole, 'enseignant') : $this->enseignantDeLaSeance($ecole);
        $seance = $this->visio($ecole, $autonome ? $enseignant : null);
        $this->consentir($enseignant, true);

        return [$ecole, $seance, $enseignant];
    }

    private function compteAvec(Institution $ecole, string $role, bool $captation): User
    {
        $compte = $this->compte($ecole, $role);
        $this->consentir($compte, $captation);

        return $compte;
    }

    private function entre(Seance $seance, User $compte): User
    {
        $this->asTenant($compte)->postJson("/api/lms/seances/{$seance->id}/join")->assertOk();

        return $compte;
    }

    private function demarrer(Seance $seance, User $enseignant): void
    {
        $this->asTenant($enseignant)->postJson("/api/lms/seances/{$seance->id}/recording/start")->assertOk();
    }

    private function consentir(User $compte, bool $captation): void
    {
        app(RecordingConsentGuard::class)->record($compte, $compte, ConsentPurpose::Capture, $captation, null, ['origine' => 'test-1926']);
    }

    /** @return array<int, int> */
    private function intervenants(Seance $seance): array
    {
        return DB::table('seance_recording_intervenants')
            ->join('seance_recordings', 'seance_recordings.id', '=', 'seance_recording_intervenants.seance_recording_id')
            ->where('seance_recordings.seance_id', $seance->id)
            ->orderBy('seance_recording_intervenants.user_id')
            ->pluck('seance_recording_intervenants.user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
