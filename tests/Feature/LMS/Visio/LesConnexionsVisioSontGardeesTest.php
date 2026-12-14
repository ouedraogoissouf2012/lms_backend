<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Jobs\DetectDisconnectedParticipants;
use App\Jobs\FinalizeSeanceAttendances;
use App\Models\ConnexionVisio;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\Seances\AutoClose\SeanceClosingService;
use App\Services\TenantManager;
use App\Services\Visio\AttendanceLifecycleService;
use App\Services\Visio\VisioParticipantsEnricher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * #1885 — chaque session de visio laisse son intervalle de connexion, et le temps d'un élève est leur CUMUL.
 *
 * Avant, une seule ligne par élève, dont `joined_at` repartait à chaque retour : 0→5 min puis 55→60 min comptait
 * 5 minutes. Les quatre chemins de sortie (sortie volontaire, inactivité, fermeture automatique, finalisation)
 * passent par le même point, qui ferme l'intervalle. Horloge figée.
 */
final class LesConnexionsVisioSontGardeesTest extends TestCase
{
    use RefreshDatabase;

    private Institution $ecole;

    private Seance $seance;

    private User $eleve;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->ecole = Institution::factory()->create();
        app(TenantManager::class)->set($this->ecole);
        $this->seance = Seance::factory()->forInstitution($this->ecole)->visioActive()->create(['visio_started_at' => now()]);
        $this->eleve = User::factory()->student()->create(['institution_id' => $this->ecole->id]);
    }

    public function test_chaque_retour_ouvre_un_intervalle_et_le_meme_retour_n_en_ouvre_pas_un_second(): void
    {
        $this->entrer();
        Carbon::setTestNow('2026-12-12 09:02:00');
        $this->entrer(); // un rechargement : la même session (#683)
        Carbon::setTestNow('2026-12-12 09:05:00');
        $this->sortir();
        Carbon::setTestNow('2026-12-12 09:55:00');
        $this->entrer();
        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->sortir();

        self::assertSame([['09:00', '09:05'], ['09:55', '10:00']], $this->intervalles());
    }

    /** Le cas de l'issue, lu par la liste des participants : 10 minutes, pas 5 ; sous le seuil, absent. */
    public function test_la_liste_des_participants_lit_le_temps_cumule_et_le_seuil_de_l_ecole(): void
    {
        $this->entrer();
        Carbon::setTestNow('2026-12-12 09:05:00');
        $this->sortir();
        Carbon::setTestNow('2026-12-12 09:55:00');
        $this->entrer();
        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->sortir();

        $fiche = $this->fiche();
        self::assertSame(10, $fiche['duration_minutes']);
        self::assertSame('Absent (17%)', $fiche['status']);

        $this->ecole->forceFill(['settings' => ['presence' => ['seuil_pourcentage' => 10]]])->save();
        self::assertSame('Présent (17%)', $this->fiche()['status'], 'Le seuil réglé par l\'école déplace la borne.');
    }

    public function test_la_finalisation_ferme_l_intervalle_a_la_fin_de_la_visio(): void
    {
        $this->entrer();
        // Un dernier signal APRÈS la fin : la finalisation retient la fin de la visio.
        $this->ligne()->forceFill(['last_seen_at' => now()->addMinutes(55)])->save();
        $this->seance->forceFill(['visio_ended_at' => now()->addMinutes(50)])->save();
        Carbon::setTestNow('2026-12-12 10:30:00');

        (new FinalizeSeanceAttendances)->handle(new NullLogger, app(AttendanceLifecycleService::class), app(RosterAuthorityFactory::class));

        self::assertSame([['09:00', '09:50']], $this->intervalles());
    }

    public function test_l_inactivite_ferme_l_intervalle_au_dernier_signal(): void
    {
        $this->entrer();
        Carbon::setTestNow('2026-12-12 09:20:00');
        $this->ligne()->forceFill(['last_seen_at' => now()])->save();
        Carbon::setTestNow('2026-12-12 09:30:00');

        app()->call([new DetectDisconnectedParticipants, 'handle']);

        self::assertSame('disconnected', $this->ligne()->status);
        self::assertSame([['09:00', '09:20']], $this->intervalles());
    }

    public function test_la_fermeture_automatique_ferme_l_intervalle(): void
    {
        $this->entrer();
        Carbon::setTestNow('2026-12-12 09:40:00');

        app(SeanceClosingService::class)->close($this->seance, 'no_participants', now());

        self::assertSame([['09:00', '09:40']], $this->intervalles());
    }

    private function entrer(): void
    {
        app(AttendanceLifecycleService::class)->record($this->seance, $this->eleve, Request::create('/'), false);
    }

    private function sortir(): void
    {
        app(AttendanceLifecycleService::class)->disconnect($this->ligne());
    }

    private function ligne(): ESBTPAttendance
    {
        return ESBTPAttendance::query()->where('seance_id', $this->seance->id)->where('user_id', $this->eleve->id)->sole();
    }

    /** @return list<array{0: string, 1: ?string}> */
    private function intervalles(): array
    {
        return ConnexionVisio::query()->where('seance_id', $this->seance->id)->where('user_id', $this->eleve->id)
            ->orderBy('entree_at')->get()
            ->map(static fn (ConnexionVisio $c): array => [$c->entree_at->format('H:i'), $c->sortie_at?->format('H:i')])
            ->all();
    }

    /** @return array<string, mixed> la fiche de l'élève, sur une durée de séance de 60 minutes, visio terminée */
    private function fiche(): array
    {
        $enrichisseur = app(VisioParticipantsEnricher::class);
        $lignes = ESBTPAttendance::query()->where('seance_id', $this->seance->id)->get();
        $eleve = ['id' => $this->eleve->id, 'nom' => 'Traoré', 'prenom' => 'Awa', 'email' => ''];

        return $enrichisseur->enrich($eleve, $lignes->keyBy('user_id')->all(), 60, null, null, 'terminee', $enrichisseur->contexte($this->seance, $lignes));
    }
}
