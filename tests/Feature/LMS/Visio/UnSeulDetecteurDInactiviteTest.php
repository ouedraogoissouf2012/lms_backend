<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Enums\InstitutionMode;
use App\Jobs\DetectDisconnectedParticipants;
use App\Models\Classe;
use App\Models\ConnexionVisio;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\TenantManager;
use App\Services\Visio\AttendanceLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1886 — UN détecteur d'inactivité, UN seuil.
 *
 * Avant, le job planifié coupait à 5 min, et la lecture de la liste des participants coupait à 3 min. Le seuil
 * appliqué dépendait donc de qui regardait l'écran, et une lecture écrivait en base. Le seuil ne change pas le
 * temps mesuré (la sortie est datée du dernier signal). Mais un élève coupé reçoit un 404 au heartbeat suivant, et
 * le front cesse alors d'en envoyer : un seuil court le coupe pour le reste du cours. Horloge figée, vrai jeton.
 */
final class UnSeulDetecteurDInactiviteTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_le_seuil_est_nomme_et_vaut_cinq_minutes(): void
    {
        self::assertSame(5, AttendanceLifecycleService::SEUIL_INACTIVITE_MINUTES);
    }

    public function test_a_quatre_minutes_sans_signal_personne_n_est_deconnecte(): void
    {
        [$parJob, $parService] = [$this->participation(4), $this->participation(4)];

        app()->call([new DetectDisconnectedParticipants, 'handle']);
        app(AttendanceLifecycleService::class)->disconnectInactive();

        self::assertSame('connected', $parJob->refresh()->status);
        self::assertSame('connected', $parService->refresh()->status, 'le service applique le MÊME seuil que le job');
    }

    public function test_a_cinq_minutes_sans_signal_le_detecteur_deconnecte(): void
    {
        $ligne = $this->participation(5);

        app()->call([new DetectDisconnectedParticipants, 'handle']);

        self::assertSame('disconnected', $ligne->refresh()->status);
        self::assertSame('09:55', $ligne->left_at?->format('H:i'), 'la sortie au dernier signal, pas à la détection');
    }

    public function test_lire_la_liste_des_participants_n_ecrit_rien(): void
    {
        $ecole = $this->ecole(InstitutionMode::Standalone);
        $enseignant = $this->membre($ecole, 'enseignant');
        $classe = $this->classe($ecole, '6e A');
        $eleve = $this->eleve($ecole, $classe, 'Ada Coupee');
        $seance = $this->seanceLocale($ecole, $classe, $enseignant);
        app(TenantManager::class)->set($ecole);
        Carbon::setTestNow('2026-12-14 09:40:00');
        app(AttendanceLifecycleService::class)->record($seance, $eleve, Request::create('/'), false);
        Carbon::setTestNow('2026-12-14 10:00:00'); // 20 min sans signal : bien au-delà de tout seuil
        app(TenantManager::class)->reset();

        $this->asTenant($enseignant)->getJson("/api/lms/seances/{$seance->id}/visio-participants")->assertOk();

        $ligne = ESBTPAttendance::query()->withoutGlobalScope('institution')->where('user_id', $eleve->id)->sole();
        self::assertSame('connected', $ligne->status, 'une lecture ne déconnecte personne');
        self::assertNull($ligne->left_at);
        self::assertNull(ConnexionVisio::query()->withoutGlobalScope('institution')->where('user_id', $eleve->id)->sole()->sortie_at);
    }

    /**
     * Un même historique donne la même sortie et la même durée, que le job ou le service le détecte. Les lignes du
     * service naissent APRÈS le passage du job (qui parcourt toutes les participations), à la même heure figée.
     */
    public function test_le_job_et_le_service_rendent_la_meme_sortie(): void
    {
        $parJob = [$this->participation(6, 30), $this->participation(null, 6)];
        app()->call([new DetectDisconnectedParticipants, 'handle']);
        $parService = [$this->participation(6, 30), $this->participation(null, 6)];
        app(AttendanceLifecycleService::class)->disconnectInactive();

        foreach ([0, 1] as $i) {
            [$job, $service] = [$parJob[$i]->refresh(), $parService[$i]->refresh()];
            self::assertSame('disconnected', $job->status);
            self::assertSame('disconnected', $service->status);
            self::assertSame($job->left_at?->format('H:i:s'), $service->left_at?->format('H:i:s'));
            self::assertSame($job->duration_minutes, $service->duration_minutes);
        }
        self::assertSame(24, $parJob[0]->duration_minutes, 'de l’arrivée (t−30) au dernier signal (t−6)');
        self::assertSame(0, $parJob[1]->duration_minutes, 'sans signal : la sortie à l’arrivée, durée nulle');
    }

    /** Le job lit toutes les écoles EXPLICITEMENT : sans école résolue, aucun avertissement « sans école ». */
    public function test_le_job_traite_toutes_les_ecoles_sans_avertissement(): void
    {
        $lignes = [$this->participation(10), $this->participation(10)];
        self::assertNotSame($lignes[0]->institution_id, $lignes[1]->institution_id);
        app(TenantManager::class)->reset();
        Log::spy();

        app()->call([new DetectDisconnectedParticipants, 'handle']);

        foreach ($lignes as $ligne) {
            self::assertSame('disconnected', $ligne->refresh()->status);
        }
        Log::shouldNotHaveReceived('warning', [
            'BelongsToInstitution: query executed without resolved tenant — scope skipped.', Mockery::any(),
        ]);
    }

    /**
     * Une participation « connected », dans sa propre école, dont le dernier signal date de `$signalIlYa` minutes
     * (null : aucun heartbeat) et l'arrivée de `$arriveeIlYa` minutes (par défaut, le dernier signal).
     */
    private function participation(?int $signalIlYa, ?int $arriveeIlYa = null): ESBTPAttendance
    {
        $ecole = Institution::factory()->create();
        $seance = Seance::factory()->forInstitution($ecole)->visioActive()->create();
        $eleve = User::factory()->student()->create(['institution_id' => $ecole->id]);

        return ESBTPAttendance::factory()->create([
            'institution_id' => $ecole->id,
            'seance_id' => $seance->id,
            'user_id' => $eleve->id,
            'status' => 'connected',
            'joined_at' => now()->subMinutes($arriveeIlYa ?? $signalIlYa ?? 0),
            'last_seen_at' => $signalIlYa === null ? null : now()->subMinutes($signalIlYa),
        ]);
    }

    /** Un élève actif de la classe (comme `ParticipantsVisioSeanceLocaleTest`). */
    private function eleve(Institution $ecole, Classe $classe, string $nom): User
    {
        $eleve = $this->membre($ecole, 'etudiant');
        $eleve->forceFill(['name' => $nom])->save();
        $this->inscrire($eleve, $classe, 'actif');

        return $eleve;
    }

    /** Une séance LOCALE de l'école, visio active (comme `ParticipantsVisioSeanceLocaleTest`). */
    private function seanceLocale(Institution $ecole, Classe $classe, User $auteur): Seance
    {
        return Seance::factory()->for($ecole)->create([
            'created_by' => $auteur->id, 'classe_id' => $classe->id, 'date_seance' => now()->subMinutes(30),
            'is_active' => true, 'visio_enabled' => true, 'visio_status' => 'active', 'visio_started_at' => now()->subMinutes(20),
            'klassci_seance_id' => null, 'klassci_enseignant_id' => null, 'klassci_classe_id' => null, 'klassci_matiere_id' => null,
        ]);
    }
}
