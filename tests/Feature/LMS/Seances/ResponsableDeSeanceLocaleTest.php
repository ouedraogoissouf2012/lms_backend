<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Seances;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\User;
use App\Services\Visio\VisioActorAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1908 (recette du 22/12, VIS03, VIS05, VIS06, SEA01) — une séance locale programmée par la
 * gestion a un RESPONSABLE : le formateur que la classe a pour cette matière (`classe_matiere`).
 * Son auteur reste `created_by`, pour la traçabilité.
 *
 * Avant : l'auteur tenait lieu d'enseignant. L'enseignante affectée ne voyait pas la séance,
 * ne pouvait pas la démarrer, et la carte présentait le compte de l'administration.
 *
 * Le responsable décide de la liste de l'enseignant, de la recherche de la gestion par
 * enseignant, des droits de gestion (`canManage`, `teacherOwns`, et leur forme requête
 * `limitToTeacherSeances`) et des conflits d'horaire. Une séance KLASSCI ne change pas.
 *
 * Jeton Bearer RÉEL, par `asTenant()`.
 */
final class ResponsableDeSeanceLocaleTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const CREER = '/api/lms/seances';

    private const A_VENIR = '/api/lms/seances/upcoming';

    private const ENSEIGNEMENT = '/api/lms/seances/my-teaching';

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

    /** T51 : l'admin programme le TP ; il en reste l'auteur, l'enseignante en est la responsable. */
    public function test_l_admin_programme_la_seance_pour_l_enseignante_de_la_matiere(): void
    {
        $seance = $this->programmeeParLAdmin();

        self::assertSame((int) $this->admin->id, (int) $seance->created_by, 'l\'auteur reste l\'admin');
        self::assertSame((int) $this->enseignante->id, (int) $seance->getAttribute('responsable_id'));
        self::assertNull($seance->klassci_enseignant_id, 'aucune identité KLASSCI pour une séance locale');
    }

    public function test_l_enseignante_voit_la_seance_dans_ses_listes_et_au_detail(): void
    {
        $seance = $this->programmeeParLAdmin();

        $this->asTenant($this->enseignante)->getJson(self::A_VENIR)->assertOk()
            ->assertJsonPath('data.*.id', [$seance->id])
            ->assertJsonPath('data.0.enseignant.id', $this->enseignante->id)
            ->assertJsonPath('data.0.enseignant.nom', $this->enseignante->name)
            // `can_be_edited` se lit à canManage : elle gère la séance.
            ->assertJsonPath('data.0.can_be_edited', true);
        $this->asTenant($this->enseignante)->getJson(self::ENSEIGNEMENT)->assertOk()
            ->assertJsonPath('data.*.id', [$seance->id]);
        $this->asTenant($this->enseignante)->getJson("/api/lms/seances/{$seance->id}/details")->assertOk()
            ->assertJsonPath('data.seance.enseignant.id', $this->enseignante->id);
        // Ajouté avec le correctif : les participants du détail nomment aussi la responsable.
        $this->asTenant($this->admin)->getJson("/api/lms/seances/{$seance->id}/details")->assertOk()
            ->assertJsonPath('data.seance.enseignant.id', $this->enseignante->id)
            ->assertJsonPath('data.participants.teacher.id', $this->enseignante->id);
    }

    public function test_l_enseignante_active_et_demarre_la_visio(): void
    {
        $seance = $this->programmeeParLAdmin();

        $this->asTenant($this->enseignante)->postJson("/api/lms/seances/{$seance->id}/activate-visio")
            ->assertOk()->assertJsonPath('success', true);
        $this->asTenant($this->enseignante)->postJson("/api/lms/seances/{$seance->id}/start-visio")
            ->assertOk()->assertJsonPath('data.visio_status', 'active');

        self::assertSame('active', $seance->fresh()?->visio_status);
        self::assertTrue(app(VisioActorAuthorization::class)->canManage($seance->fresh() ?? $seance, $this->enseignante));
    }

    public function test_un_enseignant_non_affecte_reste_refuse(): void
    {
        $seance = $this->programmeeParLAdmin();
        $seance->forceFill(['visio_enabled' => true, 'visio_type' => 'jitsi', 'visio_status' => 'programmee', 'visio_room_id' => 'salon-1908'])->save();
        $collegue = $this->membre($this->ecole, 'enseignant');

        $this->asTenant($collegue)->getJson(self::A_VENIR)->assertOk()->assertJsonPath('data', []);
        $this->asTenant($collegue)->getJson("/api/lms/seances/{$seance->id}/details")->assertNotFound();
        $this->asTenant($collegue)->postJson("/api/lms/seances/{$seance->id}/start-visio")
            ->assertForbidden()->assertJsonPath('reason', VisioActorAuthorization::NOT_AUTHORIZED);

        self::assertSame('programmee', $seance->fresh()?->visio_status, 'le refus n\'écrit rien');
        self::assertFalse(app(VisioActorAuthorization::class)->canManage($seance, $collegue));
    }

    /** La recherche de la gestion par enseignant (`teacher_id`) trouve la séance de la responsable. */
    public function test_la_gestion_trouve_la_seance_par_sa_responsable(): void
    {
        $seance = $this->programmeeParLAdmin();
        $coordinateur = $this->membre($this->ecole, 'coordinateur');

        $this->asTenant($coordinateur)->getJson(self::A_VENIR.'?teacher_id='.$this->enseignante->id)->assertOk()
            ->assertJsonPath('data.*.id', [$seance->id]);
        $this->asTenant($coordinateur)->getJson(self::A_VENIR.'?teacher_id='.$this->admin->id)->assertOk()
            ->assertJsonPath('data', []);
    }

    /**
     * Le créneau de la responsable est pris par une séance qu'elle a créée elle-même : l'admin ne lui en
     * programme pas une seconde par-dessus, dans une autre classe.
     */
    public function test_un_chevauchement_avec_une_seance_de_la_responsable_est_un_conflit(): void
    {
        $autreClasse = $this->classe($this->ecole, 'Terminale C');
        $this->programme($autreClasse, $this->matiere, $this->enseignante);
        $sienne = $this->seanceCreee($this->creer($this->enseignante, $this->classe, '09:00', '10:00'));

        $this->creer($this->admin, $autreClasse, '09:30', '10:30')
            ->assertStatus(409)
            ->assertJsonPath('reason', 'seance_schedule_conflict')
            ->assertJsonPath('conflicts.0.id', $sienne->id)
            ->assertJsonPath('conflicts.0.motifs', ['teacher']);
    }

    /** Deux séances que l'admin programme au même créneau pour deux enseignants et deux classes ne se gênent pas. */
    public function test_l_admin_programme_deux_enseignants_au_meme_creneau(): void
    {
        $autreClasse = $this->classe($this->ecole, 'Terminale C');
        $this->programme($autreClasse, $this->matiere, $this->membre($this->ecole, 'enseignant'));
        $this->programmeeParLAdmin();

        $this->creer($this->admin, $autreClasse, '09:00', '10:00')->assertCreated();
    }

    /** Un enseignant qui crée sa séance en est le responsable, comme avant. */
    public function test_l_enseignant_auteur_est_le_responsable_de_sa_seance(): void
    {
        $seance = $this->seanceCreee($this->creer($this->enseignante, $this->classe, '09:00', '10:00'));

        self::assertSame((int) $this->enseignante->id, (int) $seance->created_by);
        self::assertSame((int) $this->enseignante->id, (int) $seance->getAttribute('responsable_id'));
    }

    /** Sans formateur affecté au couple, aucun responsable : la séance reste à la gestion. */
    public function test_sans_formateur_affecte_aucun_enseignant_n_est_responsable(): void
    {
        $sansFormateur = $this->classe($this->ecole, 'Seconde A');
        $this->programme($sansFormateur, $this->matiere, null);

        $seance = $this->seanceCreee($this->creer($this->admin, $sansFormateur, '09:00', '10:00'));

        self::assertNull($seance->getAttribute('responsable_id'));
        self::assertFalse(app(VisioActorAuthorization::class)->canManage($seance, $this->enseignante));
    }

    /**
     * Les deux formes de la règle disent la même chose (patron de `HistoriqueDesPresencesEnseignantTest`) :
     * la responsable gère la séance que l'admin a créée ; un enseignant auteur d'une séance confiée à un
     * autre ne la gère plus ; la séance locale sans responsable se possède par son auteur, la règle d'avant.
     */
    public function test_la_forme_instance_et_la_forme_requete_suivent_le_responsable(): void
    {
        $collegue = $this->membre($this->ecole, 'enseignant');
        $locale = ['klassci_seance_id' => null, 'klassci_enseignant_id' => null, 'klassci_classe_id' => null, 'klassci_matiere_id' => null];
        $seances = [
            $this->ligne($locale + ['created_by' => $this->admin->id, 'responsable_id' => $this->enseignante->id]),
            $this->ligne($locale + ['created_by' => $this->enseignante->id, 'responsable_id' => $collegue->id]),
            $this->ligne($locale + ['created_by' => $this->enseignante->id, 'responsable_id' => null]),
            $this->ligne($locale + ['created_by' => $collegue->id, 'responsable_id' => null]),
        ];
        $regle = app(VisioActorAuthorization::class);
        $enseignante = $this->enseignante;

        $parInstance = array_values(array_map(
            static fn (Seance $s): int => (int) $s->id,
            array_filter($seances, static fn (Seance $s): bool => $regle->canManage($s, $enseignante)),
        ));
        $requete = Seance::query()->withoutGlobalScopes();
        $regle->limitToTeacherSeances($requete, $this->enseignante);
        /** @var list<int> $parRequete */
        $parRequete = $requete->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        self::assertSame([(int) $seances[0]->id, (int) $seances[2]->id], $parInstance, 'la forme instance');
        self::assertSame($parInstance, $parRequete, 'la requête diverge de l\'instance');
    }

    /**
     * Une séance KLASSCI ne change pas : son enseignant est son identité KLASSCI, et le miroir sans
     * identité se possède encore par `created_by` (`SeanceCacheDataBuilder`).
     */
    public function test_une_seance_klassci_garde_sa_regle(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);
        $titulaire = $this->membre($klassci, 'enseignant');
        $titulaire->forceFill(['klassci_enseignant_id' => 4242])->save();
        $autre = $this->membre($klassci, 'enseignant');
        $parIdentite = Seance::factory()->for($klassci)->create(['klassci_enseignant_id' => 4242, 'created_by' => $autre->id]);
        $sansIdentite = Seance::factory()->for($klassci)->create(['klassci_enseignant_id' => null, 'created_by' => $titulaire->id]);
        $regle = app(VisioActorAuthorization::class);

        self::assertTrue($regle->canManage($parIdentite, $titulaire));
        self::assertFalse($regle->canManage($parIdentite, $autre), 'l\'auteur d\'un miroir identifié ne le gère pas');
        self::assertTrue($regle->canManage($sansIdentite, $titulaire), 'le miroir sans identité reste à son auteur');
        self::assertNull($parIdentite->fresh()?->getAttribute('responsable_id'));
    }

    private function programmeeParLAdmin(): Seance
    {
        return $this->seanceCreee($this->creer($this->admin, $this->classe, '09:00', '10:00'));
    }

    /** @return TestResponse<JsonResponse> */
    private function creer(User $auteur, Classe $classe, string $debut, string $fin): TestResponse
    {
        return $this->asTenant($auteur)->postJson(self::CREER, [
            'titre' => 'TP de physique',
            'date_seance' => '2026-12-22T'.$debut.':00+00:00',
            'fin_seance' => '2026-12-22T'.$fin.':00+00:00',
            'classe_id' => $classe->id,
            'matiere_id' => $this->matiere->id,
        ]);
    }

    /** @param  TestResponse<JsonResponse>  $reponse */
    private function seanceCreee(TestResponse $reponse): Seance
    {
        $reponse->assertCreated();
        $seance = Seance::query()->withoutGlobalScopes()->find($reponse->json('data.id'));
        self::assertInstanceOf(Seance::class, $seance);

        return $seance;
    }

    /** @param  array<string, mixed>  $attributs */
    private function ligne(array $attributs): Seance
    {
        return Seance::factory()->for($this->ecole)->create($attributs + ['classe_id' => $this->classe->id]);
    }
}
