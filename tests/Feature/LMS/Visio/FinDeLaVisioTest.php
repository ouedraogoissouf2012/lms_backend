<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Jobs\FinalizeSeanceAttendances;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\Seances\AutoClose\SeanceClosingService;
use App\Services\Visio\AttendanceLifecycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Log\NullLogger;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1888 — la fin d'une visio s'écrit en un seul point, et un redémarrage rouvre la MÊME visio.
 *
 * Avant : la fermeture automatique ne posait pas `visio_status` (la séance restait « active » pour toujours), et un
 * redémarrage réécrivait le début sans effacer l'ancienne fin (fin avant début, mesuré en prod : séance 6, fin
 * 09:39:49, redémarrée 09:39:58). La finalisation prenait alors une visio EN COURS et consignait ses présences.
 *
 * Après : fin manuelle et fin automatique posent `terminee`, une fin n'est jamais avant le début ; un redémarrage
 * garde le premier début et efface la fin, tant que les présences ne sont pas consignées ; après, 409
 * `visio_consignee`, sans aucune écriture. Fuseau UTC, horloge figée, vrai jeton.
 */
final class FinDeLaVisioTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private Institution $ecole;

    private User $gestion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        $this->travelTo(Carbon::parse('2026-12-14 10:30:00', 'UTC'));
        $this->ecole = Institution::factory()->standalone()->create();
        $this->gestion = User::factory()->create(['institution_id' => $this->ecole->id, 'role' => 'coordinateur']);
    }

    public function test_la_fermeture_automatique_laisse_la_visio_terminee(): void
    {
        $seance = $this->visio(['visio_started_at' => '2026-12-14 10:00:00']);

        app(SeanceClosingService::class)->close($seance, 'no_participants', now());

        $this->assertTerminee($seance, '2026-12-14 10:30:00');
    }

    /** Une sortie d'avant le début (session antérieure) ne date pas la fin : seules comptent les sorties de CETTE visio. */
    public function test_une_sortie_anterieure_au_debut_ne_date_pas_la_fin(): void
    {
        $seance = $this->visio(['visio_started_at' => '2026-12-14 10:00:00']);
        $enseignant = User::factory()->teacher()->create(['institution_id' => $this->ecole->id]);
        ESBTPAttendance::factory()->create([
            'seance_id' => $seance->id, 'user_id' => $enseignant->id, 'status' => 'disconnected',
            'joined_at' => '2026-12-14 09:30:00', 'left_at' => '2026-12-14 09:39:49',
        ]);

        app(SeanceClosingService::class)->close($seance, 'teacher_disconnected', now());

        $this->assertTerminee($seance, '2026-12-14 10:30:00');
    }

    /** La fin manuelle passe par le même point : `terminee`, inactive, horodatée. */
    public function test_la_fin_manuelle_laisse_la_visio_terminee(): void
    {
        $seance = $this->visio(['visio_started_at' => '2026-12-14 10:00:00']);

        $this->asTenant($this->gestion)->postJson("/api/lms/seances/{$seance->id}/end-visio")->assertOk();

        $this->assertTerminee($seance, '2026-12-14 10:30:00');
    }

    /** Le cas de prod : fermée à 10:20, redémarrée à 10:30. Le premier début reste, la fin s'efface. */
    public function test_un_redemarrage_avant_consignation_rouvre_la_meme_visio(): void
    {
        $seance = $this->visio(['visio_started_at' => '2026-12-14 10:00:00']);
        app(SeanceClosingService::class)->close($seance, 'no_participants', Carbon::parse('2026-12-14 10:20:00', 'UTC'));

        $this->asTenant($this->gestion)->postJson("/api/lms/seances/{$seance->id}/start-visio")->assertOk();

        $ligne = $seance->fresh();
        self::assertSame('active', $ligne?->visio_status);
        self::assertTrue((bool) $ligne->visio_active);
        self::assertSame('2026-12-14 10:00:00', $ligne->visio_started_at?->utc()->format('Y-m-d H:i:s'), 'premier début gardé');
        self::assertNull($ligne->visio_ended_at, 'l ancienne fin est effacée');
    }

    /** Rouverte, la visio n'est plus prise par la finalisation : ses présences ne sont pas consignées en cours de cours. */
    public function test_une_visio_rouverte_n_est_ni_finalisee_ni_consignee(): void
    {
        $seance = $this->visio(['visio_started_at' => '2026-12-14 09:00:00']);
        app(SeanceClosingService::class)->close($seance, 'no_participants', Carbon::parse('2026-12-14 09:20:00', 'UTC'));
        $this->asTenant($this->gestion)->postJson("/api/lms/seances/{$seance->id}/start-visio")->assertOk();
        $eleve = User::factory()->student()->create(['institution_id' => $this->ecole->id]);
        $present = ESBTPAttendance::factory()->create([
            'seance_id' => $seance->id, 'user_id' => $eleve->id, 'status' => 'connected',
            'joined_at' => '2026-12-14 10:25:00', 'last_seen_at' => '2026-12-14 10:29:00',
        ]);

        (new FinalizeSeanceAttendances)->handle(new NullLogger, app(AttendanceLifecycleService::class), app(RosterAuthorityFactory::class));

        self::assertSame('connected', $present->fresh()?->status, 'l élève de la visio rouverte reste connecté');
        self::assertNull($seance->fresh()?->presences_consignees_at);
    }

    /** Présences déjà consignées : 409 `visio_consignee`, le message dit quoi faire, et rien n'est écrit. */
    public function test_un_redemarrage_apres_consignation_est_refuse(): void
    {
        $seance = $this->visio([
            'visio_status' => 'terminee', 'visio_active' => false, 'visio_started_at' => '2026-12-14 09:00:00',
            'visio_ended_at' => '2026-12-14 09:20:00', 'presences_consignees_at' => '2026-12-14 09:50:00',
        ]);

        $this->asTenant($this->gestion)->postJson("/api/lms/seances/{$seance->id}/start-visio")
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('reason', 'visio_consignee')
            ->assertJsonPath('message', 'Les présences de cette séance sont déjà arrêtées. Créez une nouvelle séance pour reprendre le cours.');

        $this->assertTerminee($seance, '2026-12-14 09:20:00');
        self::assertSame('2026-12-14 09:00:00', $seance->fresh()?->visio_started_at?->utc()->format('Y-m-d H:i:s'));
    }

    /** Un second clic sur « Démarrer » pendant la visio ne déplace pas son début. */
    public function test_un_double_demarrage_garde_le_premier_debut(): void
    {
        $seance = $this->visio(['visio_started_at' => '2026-12-14 10:00:00']);

        $this->asTenant($this->gestion)->postJson("/api/lms/seances/{$seance->id}/start-visio")->assertOk();

        self::assertSame('2026-12-14 10:00:00', $seance->fresh()?->visio_started_at?->utc()->format('Y-m-d H:i:s'));
    }

    /** Témoin : un premier démarrage horodate maintenant et retient qui démarre. */
    public function test_un_premier_demarrage_horodate_maintenant(): void
    {
        $seance = $this->visio(['visio_status' => 'programmee', 'visio_active' => false]);

        $this->asTenant($this->gestion)->postJson("/api/lms/seances/{$seance->id}/start-visio")->assertOk();

        $ligne = $seance->fresh();
        self::assertSame('2026-12-14 10:30:00', $ligne?->visio_started_at?->utc()->format('Y-m-d H:i:s'));
        self::assertSame($this->gestion->id, $ligne->visio_demarree_par_id);
        self::assertNull($ligne->visio_ended_at);
    }

    private function assertTerminee(Seance $seance, string $fin): void
    {
        $ligne = $seance->fresh();
        self::assertSame('terminee', $ligne?->visio_status);
        self::assertFalse((bool) $ligne->visio_active);
        self::assertSame($fin, $ligne->visio_ended_at?->utc()->format('Y-m-d H:i:s'));
    }

    /** Une séance LOCALE en cours (début 10:00, fin estimée 12:00), visio active, sans élève. @param array<string, mixed> $attributs */
    private function visio(array $attributs): Seance
    {
        return Seance::factory()->for($this->ecole)->withVisio()->create($attributs + [
            'date_seance' => '2026-12-14 10:00:00', 'is_active' => true, 'visio_status' => 'active', 'visio_active' => true,
            'created_by' => $this->gestion->id, 'klassci_seance_id' => null, 'klassci_enseignant_id' => null,
            'klassci_classe_id' => null, 'klassci_matiere_id' => null,
        ]);
    }
}
