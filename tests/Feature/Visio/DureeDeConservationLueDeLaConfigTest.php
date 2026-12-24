<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Models\SeanceRecording;
use App\Services\Retention\Policies\SeanceRecordingsPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsVisioSeanceLocale;
use Tests\TestCase;

/**
 * #1918 — la durée de conservation d'un enregistrement, servie au front (`retention_days`), est celle que la purge
 * applique : `config/recordings.php`, et non 365 écrit en dur (`SeanceRecording::toRecordingPayload`,
 * `RecordingStateCache::idleState`). Une école qui change la durée ne doit pas lire une durée fausse à l'écran.
 * Sous vrai jeton porteur, sur `GET /api/lms/seances/{id}/recording`.
 */
final class DureeDeConservationLueDeLaConfigTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsVisioSeanceLocale;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        Queue::fake();
        $this->ecoleAutonome();
    }

    public function test_sans_enregistrement_l_etat_inactif_sert_la_duree_de_la_config(): void
    {
        Config::set('recordings.retention_days', 30);
        $auteur = $this->compte('teacher');
        $seance = $this->seanceLocaleActive($auteur);

        $this->asTenant($auteur)->getJson("/api/lms/seances/{$seance->id}/recording")
            ->assertOk()
            ->assertJsonPath('data.recording.status', 'idle')
            ->assertJsonPath('data.recording.retention_days', 30);
    }

    public function test_un_enregistrement_sert_la_duree_de_la_config(): void
    {
        Config::set('recordings.retention_days', 30);
        $auteur = $this->compte('teacher');
        $seance = $this->seanceLocaleActive($auteur);
        SeanceRecording::factory()->create(['seance_id' => $seance->id, 'institution_id' => $this->ecole->id]);

        $this->asTenant($auteur)->getJson("/api/lms/seances/{$seance->id}/recording")
            ->assertOk()
            ->assertJsonPath('data.recording.retention_days', 30);
    }

    /** La purge et l'écran lisent la MÊME valeur : une seule source. */
    public function test_la_purge_et_l_ecran_disent_la_meme_duree(): void
    {
        Config::set('recordings.retention_days', 45);
        $enregistrement = SeanceRecording::factory()->make();

        self::assertSame(45, app(SeanceRecordingsPolicy::class)->defaultGraceDays());
        self::assertSame(45, $enregistrement->toRecordingPayload()['retention_days']);
    }

    /** Une valeur illisible, nulle ou négative retombe sur un an, la règle de la purge (`LecteurDEntiers::positif`). */
    public function test_une_valeur_illisible_retombe_sur_un_an(): void
    {
        foreach (['abc', 0, -5, null] as $brut) {
            Config::set('recordings.retention_days', $brut);

            self::assertSame(365, SeanceRecording::factory()->make()->toRecordingPayload()['retention_days'], var_export($brut, true));
            self::assertSame(365, app(SeanceRecordingsPolicy::class)->defaultGraceDays(), var_export($brut, true));
        }
    }
}
