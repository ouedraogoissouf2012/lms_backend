<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\SeanceRecordingStatus;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #1917 — la migration `2026_12_24_100000` reprend le lanceur des enregistrements déjà faits.
 *
 * La Diffusion se lit sur le consentement de celui qui a lancé l'enregistrement. Avant elle, le
 * démarrage ne le consignait que dans le journal d'audit. La reprise lit ce journal, à défaut le
 * responsable de la séance (`ResponsableDeSeance::idDe` : `responsable_id`, sinon `created_by`).
 *
 * @see database/migrations/2026_12_24_100000_add_started_by_user_id_to_seance_recordings.php
 */
final class LanceurDesEnregistrementsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Institution $ecole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ecole = Institution::factory()->create();
    }

    /** La migration est anonyme : on la charge par son chemin, comme le migrateur. */
    private function jouerLaMigration(): void
    {
        $migration = require database_path('migrations/2026_12_24_100000_add_started_by_user_id_to_seance_recordings.php');

        $migration->up();
    }

    public function test_le_journal_d_audit_donne_le_lanceur(): void
    {
        $lanceur = $this->enseignant();
        $enregistrement = $this->enregistrementHerite($this->seance(createdBy: $this->enseignant()->id));
        $this->journaliserLeDemarrage($enregistrement, $lanceur);

        $this->jouerLaMigration();

        self::assertSame($lanceur->id, $this->lanceurDe($enregistrement));
    }

    public function test_sans_journal_le_responsable_de_la_seance_est_repris(): void
    {
        $responsable = $this->enseignant();
        $seance = $this->seance(createdBy: $this->enseignant()->id);
        DB::table('seances')->where('id', $seance->id)->update(['responsable_id' => $responsable->id]);
        $enregistrement = $this->enregistrementHerite($seance);

        $this->jouerLaMigration();

        self::assertSame($responsable->id, $this->lanceurDe($enregistrement));
    }

    public function test_sans_journal_ni_responsable_l_auteur_de_la_seance_est_repris(): void
    {
        $auteur = $this->enseignant();
        $enregistrement = $this->enregistrementHerite($this->seance(createdBy: $auteur->id));

        $this->jouerLaMigration();

        self::assertSame($auteur->id, $this->lanceurDe($enregistrement));
    }

    public function test_un_lanceur_deja_consigne_ne_bouge_pas_et_la_reprise_se_rejoue(): void
    {
        $lanceur = $this->enseignant();
        $enregistrement = $this->enregistrementHerite($this->seance(createdBy: $this->enseignant()->id));
        DB::table('seance_recordings')->where('id', $enregistrement->id)->update(['started_by_user_id' => $lanceur->id]);

        $this->jouerLaMigration();
        $this->jouerLaMigration();

        self::assertSame($lanceur->id, $this->lanceurDe($enregistrement));
    }

    private function enseignant(): User
    {
        return User::factory()->teacher()->for($this->ecole)->create();
    }

    private function seance(int $createdBy): Seance
    {
        return Seance::factory()->forInstitution($this->ecole)->create(['created_by' => $createdBy, 'klassci_enseignant_id' => null]);
    }

    /** Un enregistrement fait avant la colonne : son lanceur n'est pas consigné. */
    private function enregistrementHerite(Seance $seance): SeanceRecording
    {
        $enregistrement = SeanceRecording::withoutGlobalScope('institution')->create([
            'seance_id' => $seance->id,
            'institution_id' => $this->ecole->id,
            'status' => SeanceRecordingStatus::Ready,
            'started_at' => now()->subHour(),
        ]);
        DB::table('seance_recordings')->where('id', $enregistrement->id)->update(['started_by_user_id' => null]);

        return $enregistrement;
    }

    private function journaliserLeDemarrage(SeanceRecording $enregistrement, User $lanceur): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $lanceur->id,
            'institution_id' => $this->ecole->id,
            'action' => 'visio_recording_start',
            'auditable_type' => $enregistrement->getMorphClass(),
            'auditable_id' => $enregistrement->id,
            'created_at' => now()->subHour(),
        ]);
    }

    private function lanceurDe(SeanceRecording $enregistrement): ?int
    {
        $id = DB::table('seance_recordings')->where('id', $enregistrement->id)->value('started_by_user_id');

        return is_numeric($id) ? (int) $id : null;
    }
}
