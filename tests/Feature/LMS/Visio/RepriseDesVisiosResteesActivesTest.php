<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #1888 — la reprise des deux séances restées « active » en prod (mesure M1 du 14/12, lecture seule) :
 *
 * - séance 6 : active, fin 09:39:49 AVANT le début 09:39:58 (un redémarrage). Sa fin devient la dernière sortie
 *   postérieure au début (09:56:05), ou le début s'il n'y en a aucune ;
 * - séance 11 : active, fin 11:45:27 après le début : seul le statut change.
 *
 * Statut `terminee`, `visio_active` faux. `presences_consignees_at` (posé par la migration de #1898) reste. Idempotente ;
 * une séance hors de la liste, même fautive, n'est pas touchée.
 */
final class RepriseDesVisiosResteesActivesTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_14_030000_reprend_les_visios_restees_actives.php';

    private Institution $ecole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ecole = Institution::factory()->create();
    }

    public function test_les_deux_seances_mesurees_sont_terminees_et_bornees(): void
    {
        $this->seance(6, '2026-09-23 09:39:58', '2026-09-23 09:39:49', true);
        $this->sortie(6, '2026-09-23 09:30:00'); // d'une session antérieure : ne compte pas
        $this->sortie(6, '2026-09-23 09:41:50');
        $this->sortie(6, '2026-09-23 09:56:05');
        $this->seance(11, '2026-11-27 10:48:00', '2026-11-27 11:45:27', false);

        $this->migrer();

        $this->assertReprise(6, '2026-09-23 09:56:05');
        $this->assertReprise(11, '2026-11-27 11:45:27');
    }

    public function test_sans_sortie_apres_le_debut_la_fin_est_le_debut(): void
    {
        $this->seance(6, '2026-09-23 09:39:58', '2026-09-23 09:39:49', true);

        $this->migrer();

        $this->assertReprise(6, '2026-09-23 09:39:58');
    }

    public function test_une_seance_hors_de_la_liste_n_est_pas_touchee_et_la_reprise_est_idempotente(): void
    {
        $this->seance(6, '2026-09-23 09:39:58', '2026-09-23 09:39:49', true);
        $this->sortie(6, '2026-09-23 09:56:05');
        $this->seance(12, '2026-10-01 10:00:00', '2026-10-01 09:00:00', true);
        $avant = $this->ligne(12);

        $this->migrer();
        $apres = $this->ligne(6);
        $this->migrer();

        self::assertEquals($avant, $this->ligne(12), 'hors de la liste mesurée : intacte');
        self::assertEquals($apres, $this->ligne(6), 'une seconde passe ne change rien');
    }

    private function seance(int $id, string $debut, string $fin, bool $active): void
    {
        Seance::factory()->forInstitution($this->ecole)->withVisio()->create([
            'id' => $id, 'visio_status' => 'active', 'visio_active' => $active, 'visio_started_at' => $debut,
            'visio_ended_at' => $fin, 'presences_consignees_at' => '2026-12-14 01:04:56', 'date_seance' => '2026-09-18 10:00:00',
        ]);
    }

    private function sortie(int $seanceId, string $sortie): void
    {
        ESBTPAttendance::factory()->create([
            'seance_id' => $seanceId, 'user_id' => User::factory()->create(['institution_id' => $this->ecole->id])->id,
            'status' => 'disconnected', 'joined_at' => '2026-09-23 09:00:00', 'left_at' => $sortie,
        ]);
    }

    private function migrer(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->up();
    }

    private function assertReprise(int $id, string $fin): void
    {
        $ligne = $this->ligne($id);
        self::assertSame('terminee', $ligne['visio_status']);
        self::assertSame(0, (int) $ligne['visio_active']);
        self::assertSame($fin, substr((string) $ligne['visio_ended_at'], 0, 19));
        self::assertSame('2026-12-14 01:04:56', substr((string) $ligne['presences_consignees_at'], 0, 19), 'reste consignée');
    }

    /** @return array<string, mixed> */
    private function ligne(int $id): array
    {
        return (array) DB::table('seances')->where('id', $id)->first();
    }
}
