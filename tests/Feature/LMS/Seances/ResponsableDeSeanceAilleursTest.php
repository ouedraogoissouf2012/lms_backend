<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Seances;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\User;
use App\Services\Attendances\Heures\FiltresDHeures;
use App\Services\Attendances\Heures\HeuresEmargees;
use App\Services\Attendances\Heures\LocalHeuresDeLEnseignant;
use App\Services\Notification\VisioNotificationTargets;
use App\Services\Visio\Recording\LocaleCiblesDeLaSeance;
use App\Services\Visio\Recording\SeanceRecordingAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1908, suite : une fois la séance confiée à sa RESPONSABLE, tout ce qui lisait l'auteur
 * (`created_by`) comme enseignant de la séance doit lire la responsable. Sinon elle démarre sa
 * visio, mais ne peut pas l'enregistrer, ses heures passent en « par un autre », elle n'est pas
 * avertie, et son tableau de bord comme son historique l'ignorent.
 *
 * La séance est programmée par l'admin, par l'API, pour l'enseignante du couple classe + matière.
 * Jeton Bearer RÉEL, par `asTenant()`, pour chaque route.
 */
final class ResponsableDeSeanceAilleursTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private Institution $ecole;

    private Classe $classe;

    private Matiere $matiere;

    private User $enseignante;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        Queue::fake();
        Carbon::setTestNow('2026-12-22 08:30:00');

        $this->ecole = $this->ecole();
        $this->classe = $this->classe($this->ecole, 'Terminale B');
        $this->matiere = $this->matiere($this->ecole, 'Physique');
        $this->enseignante = $this->membre($this->ecole, 'enseignant');
        $this->programme($this->classe, $this->matiere, $this->enseignante);
        $this->admin = $this->membre($this->ecole, 'superAdmin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_la_responsable_controle_et_demarre_l_enregistrement(): void
    {
        $seance = $this->programmeeParLAdmin();
        $id = $seance->id;
        $this->asTenant($this->enseignante)->postJson("/api/lms/seances/{$id}/activate-visio")->assertOk();
        $this->asTenant($this->enseignante)->postJson("/api/lms/seances/{$id}/start-visio")->assertOk();
        $this->asTenant($this->enseignante)
            ->postJson('/api/lms/visio/consent', ['captation' => true, 'diffusion' => true, 'reutilisation' => false])
            ->assertOk();

        $this->asTenant($this->enseignante)->postJson("/api/lms/seances/{$id}/recording/start")
            ->assertOk()
            ->assertJsonPath('data.recording.status', 'recording');

        $acces = app(SeanceRecordingAccessService::class);
        $ligne = $seance->fresh() ?? $seance;
        self::assertTrue($acces->canControl($ligne, $this->enseignante));
        self::assertTrue($acces->canRead($ligne, $this->enseignante));
        self::assertFalse($acces->canControl($ligne, $this->membre($this->ecole, 'enseignant')), 'un collègue reste refusé');
        // La vidéo se range dans le cours de la responsable, jamais dans celui de l'auteur.
        self::assertSame([(int) $this->enseignante->id], app(LocaleCiblesDeLaSeance::class)->enseignants($ligne));
    }

    /** Démarrée et terminée par sa responsable, la séance compte : elle n'est pas « par un autre ». */
    public function test_les_heures_de_la_responsable_comptent_et_le_rapport_la_nomme(): void
    {
        $seance = $this->emargeeParLaResponsable();
        $heures = app(LocalHeuresDeLEnseignant::class);

        self::assertSame(HeuresEmargees::COMPTEE, HeuresEmargees::statut($seance));
        $siennes = $heures->mesHeures($this->enseignante, '2026-12');
        self::assertSame([[(int) $seance->id, HeuresEmargees::COMPTEE]], array_map(
            static fn (array $ligne): array => [$ligne['seance_id'], $ligne['statut']],
            $siennes['seances'],
        ));

        $rapport = $heures->rapport($this->admin, new FiltresDHeures('2026-12-01', '2026-12-31'));
        self::assertSame([(int) $this->enseignante->id], array_column($rapport['enseignants'], 'enseignant_id'));
        self::assertSame($this->enseignante->name, $rapport['enseignants'][0]['nom']);
        self::assertSame(1, $rapport['enseignants'][0]['comptees']);

        $filtre = $heures->rapport($this->admin, new FiltresDHeures('2026-12-01', '2026-12-31', (int) $this->enseignante->id));
        self::assertSame([(int) $this->enseignante->id], array_column($filtre['enseignants'], 'enseignant_id'));
        $admin = $heures->rapport($this->admin, new FiltresDHeures('2026-12-01', '2026-12-31', (int) $this->admin->id));
        self::assertSame([], $admin['enseignants'], 'l\'auteur n\'a pas d\'heures pour cette séance');
    }

    public function test_les_notifications_de_la_visio_visent_la_responsable(): void
    {
        $seance = $this->programmeeParLAdmin();

        $cible = app(VisioNotificationTargets::class)->enseignant(['seance_locale_id' => $seance->id, 'klassci_enseignant_id' => null]);

        self::assertNotNull($cible);
        self::assertSame((int) $this->enseignante->id, (int) $cible->id);
    }

    public function test_le_tableau_de_bord_de_la_responsable_compte_la_seance(): void
    {
        $seance = $this->programmeeParLAdmin();

        $this->asTenant($this->enseignante)->getJson('/api/proxy/me/teacher-dashboard')->assertOk()
            ->assertJsonPath('data.prochaines_seances.*.id', [$seance->id])
            ->assertJsonPath('data.statistiques.heures.total_seances', 1);
    }

    public function test_l_historique_de_la_responsable_montre_la_seance(): void
    {
        $seance = $this->emargeeParLaResponsable();

        $this->asTenant($this->enseignante)->getJson('/api/lms/seances/history')->assertOk()
            ->assertJsonPath('data.*.id', [$seance->id]);
        $this->asTenant($this->membre($this->ecole, 'enseignant'))->getJson('/api/lms/seances/history')->assertOk()
            ->assertJsonPath('data', []);
    }

    private function programmeeParLAdmin(): Seance
    {
        $reponse = $this->asTenant($this->admin)->postJson('/api/lms/seances', [
            'titre' => 'TP de physique',
            'date_seance' => '2026-12-22T09:00:00+00:00',
            'fin_seance' => '2026-12-22T10:00:00+00:00',
            'classe_id' => $this->classe->id,
            'matiere_id' => $this->matiere->id,
        ])->assertCreated();
        $seance = Seance::query()->withoutGlobalScopes()->find($reponse->json('data.id'));
        self::assertInstanceOf(Seance::class, $seance);

        return $seance;
    }

    /** La visio de la séance, démarrée puis terminée par sa responsable ; l'horloge passe après. */
    private function emargeeParLaResponsable(): Seance
    {
        $seance = $this->programmeeParLAdmin();
        $seance->forceFill([
            'visio_enabled' => true,
            'visio_status' => 'terminee',
            'visio_started_at' => '2026-12-22 09:00:00',
            'visio_ended_at' => '2026-12-22 10:00:00',
            'visio_demarree_par_id' => $this->enseignante->id,
        ])->save();
        Carbon::setTestNow('2026-12-22 12:00:00');

        return $seance->fresh() ?? $seance;
    }
}
