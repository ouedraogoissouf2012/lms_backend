<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Seances;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\EmploiDuTemps;
use App\Models\Institution;
use App\Models\LigneEmploiDuTemps;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * lms_backend#1941, point 3 (recette du 22/12, SEA01 et VIS04). Décision du user du 01/01/2027 :
 * la gestion CHOISIT le responsable d'une séance, en création et en modification, parmi les seuls
 * ÉLIGIBLES de la classe et de la matière :
 * - le formateur du couple (`classe_matiere`) ;
 * - les enseignants des lignes de la grille hebdomadaire en vigueur de cette classe pour cette matière.
 *
 * Ce sont des enseignants de l'école, comptes en attente d'activation compris. Un autre est refusé
 * (422 `responsable_non_eligible`), `null` laisse la séance à la gestion, et sans classe ou sans
 * matière seul `null` passe. Champ absent : le choix d'avant (`pourLaCreation`). Le PUT ne change que
 * ce qu'il reçoit. L'enseignant qui crée sa séance en reste responsable. Le volet KLASSCI refuse,
 * comme avant.
 *
 * Deux écoles aux MÊMES libellés : un enseignant de l'autre école n'est jamais éligible. Jeton Bearer
 * RÉEL (`asTenant()`), aucun identifiant en dur.
 */
final class ResponsableChoisiTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const CREER = '/api/lms/seances';

    private const ELIGIBLES = '/api/lms/seances/responsables-eligibles';

    private const NON_ELIGIBLE = 'responsable_non_eligible';

    private Institution $ecole;

    private Classe $classe;

    private Matiere $matiere;

    /** Le formateur du couple, compte en attente d'activation. */
    private User $formateur;

    /** L'enseignante d'une ligne de la grille en vigueur, pour cette classe et cette matière. */
    private User $deLaGrille;

    /** Un enseignant de l'école, affecté nulle part. */
    private User $horsAffectation;

    private User $admin;

    private User $coordinateur;

    /** Le formateur du même couple, aux mêmes libellés, dans l'autre école. */
    private User $dAilleurs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        Queue::fake();
        Carbon::setTestNow('2027-01-04 08:00:00');

        $this->ecole = $this->ecole();
        $this->classe = $this->classe($this->ecole, 'Terminale B');
        $this->matiere = $this->matiere($this->ecole, 'Physique');
        $this->formateur = $this->enseignant($this->ecole, 'Binta Koné');
        $this->formateur->forceFill(['activation_en_attente' => true])->save();
        $this->deLaGrille = $this->enseignant($this->ecole, 'Awa Diallo');
        $this->horsAffectation = $this->enseignant($this->ecole, 'Aïcha Traoré');
        $this->programme($this->classe, $this->matiere, $this->formateur);
        $this->grille($this->classe, $this->matiere, $this->deLaGrille, true);
        $this->admin = $this->membre($this->ecole, 'superAdmin');
        $this->coordinateur = $this->membre($this->ecole, 'coordinateur');

        $autre = $this->ecole();
        $this->dAilleurs = $this->enseignant($autre, 'Binta Koné');
        $this->programme($this->classe($autre, 'Terminale B'), $this->matiere($autre, 'Physique'), $this->dAilleurs);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ───────────────────────── la liste des éligibles

    /** @return iterable<string, array{string, string}> */
    public static function gestionEtVersion(): iterable
    {
        yield 'admin, api' => ['admin', '/api'];
        yield 'coordinateur, api' => ['coordinateur', '/api'];
        yield 'admin, api/v1' => ['admin', '/api/v1'];
        yield 'coordinateur, api/v1' => ['coordinateur', '/api/v1'];
    }

    #[DataProvider('gestionEtVersion')]
    public function test_la_gestion_lit_les_eligibles_du_couple_et_de_la_grille(string $qui, string $prefixe): void
    {
        $gestion = $qui === 'admin' ? $this->admin : $this->coordinateur;

        $this->asTenant($gestion)->getJson(str_replace('/api', $prefixe, self::ELIGIBLES).$this->couple())
            ->assertOk()
            ->assertJsonPath('success', true)
            // Par nom : Awa Diallo (grille), puis Binta Koné (formateur) ; ni l'enseignante hors affectation,
            // ni le formateur homonyme de l'autre école.
            ->assertJsonPath('data.*.id', [$this->deLaGrille->id, $this->formateur->id])
            ->assertJsonPath('data.*.nom', ['Awa Diallo', 'Binta Koné'])
            ->assertJsonPath('data.*.activation_en_attente', [false, true])
            // Le préremplissage : le choix du serveur (`pourLaCreation`), le formateur du couple.
            ->assertJsonPath('meta.responsable_propose_id', $this->formateur->id);
    }

    public function test_une_grille_qui_n_est_plus_en_vigueur_ou_une_autre_matiere_ne_rend_pas_eligible(): void
    {
        $this->grille($this->classe, $this->matiere, $this->horsAffectation, false);
        $chimie = $this->matiere($this->ecole, 'Chimie');
        $this->programme($this->classe, $chimie, null);
        $chimiste = $this->enseignant($this->ecole, 'Aminata Chimie');
        $this->grille($this->classe, $chimie, $chimiste, true);

        $this->asTenant($this->admin)->getJson(self::ELIGIBLES.$this->couple())->assertOk()
            ->assertJsonPath('data.*.id', [$this->deLaGrille->id, $this->formateur->id]);
        $this->asTenant($this->admin)->getJson(self::ELIGIBLES.$this->couple($this->classe, $chimie))->assertOk()
            ->assertJsonPath('data.*.id', [$chimiste->id])
            ->assertJsonPath('meta.responsable_propose_id', null);
    }

    public function test_sans_classe_ou_sans_matiere_aucun_eligible(): void
    {
        $this->asTenant($this->admin)->getJson(self::ELIGIBLES)->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.responsable_propose_id', null);
        $this->asTenant($this->admin)->getJson(self::ELIGIBLES.'?classe_id='.$this->classe->id)->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_une_classe_de_l_autre_ecole_est_introuvable(): void
    {
        $ailleurs = Classe::query()->withoutGlobalScopes()->where('institution_id', '!=', $this->ecole->id)->firstOrFail();

        $this->asTenant($this->admin)->getJson(self::ELIGIBLES.$this->couple($ailleurs))
            ->assertNotFound()->assertJsonPath('reason', 'class_out_of_scope');
    }

    public function test_une_ecole_klassci_refuse_la_liste_comme_la_creation(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);

        $this->asTenant($this->membre($klassci, 'superAdmin'))->getJson(self::ELIGIBLES.$this->couple())
            ->assertForbidden()->assertJsonPath('reason', 'seance_managed_by_klassci');
    }

    public function test_un_eleve_n_a_pas_acces_a_la_liste(): void
    {
        $this->asTenant($this->membre($this->ecole, 'etudiant'))->getJson(self::ELIGIBLES.$this->couple())
            ->assertForbidden();
    }

    // ───────────────────────── la création

    public function test_l_admin_choisit_l_enseignante_de_la_grille(): void
    {
        $seance = $this->creee($this->creer($this->admin, ['responsable_id' => $this->deLaGrille->id]));

        self::assertSame((int) $this->deLaGrille->id, (int) $seance->getAttribute('responsable_id'));
        self::assertSame((int) $this->admin->id, (int) $seance->created_by, 'l\'auteur reste l\'admin');
        $this->asTenant($this->deLaGrille)->getJson('/api/lms/seances/upcoming')->assertOk()
            ->assertJsonPath('data.*.id', [$seance->id]);
        $this->asTenant($this->formateur)->getJson('/api/lms/seances/upcoming')->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_le_coordinateur_choisit_le_formateur_en_attente_d_activation(): void
    {
        $seance = $this->creee($this->creer($this->coordinateur, ['responsable_id' => $this->formateur->id]));

        self::assertSame((int) $this->formateur->id, (int) $seance->getAttribute('responsable_id'));
    }

    /** @return iterable<string, array{string}> */
    public static function nonEligibles(): iterable
    {
        yield 'un enseignant affecté nulle part' => ['horsAffectation'];
        yield 'le formateur homonyme de l\'autre école' => ['dAilleurs'];
        yield 'un compte de la gestion' => ['coordinateur'];
    }

    #[DataProvider('nonEligibles')]
    public function test_un_non_eligible_est_refuse_et_rien_n_est_ecrit(string $qui): void
    {
        $this->creer($this->admin, ['responsable_id' => $this->{$qui}->id])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('reason', self::NON_ELIGIBLE);

        self::assertSame(0, Seance::query()->withoutGlobalScopes()->count(), 'rien n\'est écrit');
    }

    public function test_un_id_inexistant_est_refuse_comme_non_eligible(): void
    {
        $inexistant = (int) User::query()->withoutGlobalScopes()->max('id') + 1;

        $this->creer($this->admin, ['responsable_id' => $inexistant])
            ->assertUnprocessable()->assertJsonPath('reason', self::NON_ELIGIBLE);
    }

    public function test_null_laisse_la_seance_a_la_gestion(): void
    {
        $seance = $this->creee($this->creer($this->admin, ['responsable_id' => null]));

        self::assertNull($seance->getAttribute('responsable_id'));
    }

    public function test_champ_absent_le_serveur_garde_son_choix(): void
    {
        $seance = $this->creee($this->creer($this->admin, []));

        self::assertSame((int) $this->formateur->id, (int) $seance->getAttribute('responsable_id'));
    }

    public function test_sans_classe_seul_null_est_accepte(): void
    {
        $sansClasse = ['classe_id' => null, 'matiere_id' => null, 'matiere_nom' => 'Physique'];

        $this->creer($this->admin, $sansClasse + ['responsable_id' => $this->formateur->id])
            ->assertUnprocessable()->assertJsonPath('reason', self::NON_ELIGIBLE);
        $seance = $this->creee($this->creer($this->admin, $sansClasse + ['responsable_id' => null]));

        self::assertNull($seance->getAttribute('responsable_id'));
    }

    public function test_l_enseignant_qui_cree_sa_seance_en_reste_responsable(): void
    {
        $this->creer($this->deLaGrille, ['responsable_id' => $this->formateur->id])
            ->assertUnprocessable()->assertJsonPath('reason', self::NON_ELIGIBLE);
        $this->creer($this->deLaGrille, ['responsable_id' => null])
            ->assertUnprocessable()->assertJsonPath('reason', self::NON_ELIGIBLE);
        $seance = $this->creee($this->creer($this->deLaGrille, ['responsable_id' => $this->deLaGrille->id]));

        self::assertSame((int) $this->deLaGrille->id, (int) $seance->getAttribute('responsable_id'));
        self::assertSame(1, Seance::query()->withoutGlobalScopes()->count());
    }

    public function test_un_responsable_qui_n_est_pas_un_entier_est_une_charge_invalide(): void
    {
        $this->creer($this->admin, ['responsable_id' => 'Awa'])
            ->assertUnprocessable()->assertJsonValidationErrors('responsable_id');
    }

    public function test_une_ecole_klassci_refuse_toujours_la_creation(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);
        $enseignant = $this->membre($klassci, 'enseignant');

        $this->asTenant($this->membre($klassci, 'superAdmin'))->postJson(self::CREER, [
            'titre' => 'TP de physique', 'date_seance' => '2027-01-05T09:00:00+00:00', 'responsable_id' => $enseignant->id,
        ])->assertForbidden()->assertJsonPath('reason', 'seance_managed_by_klassci');

        self::assertSame(0, Seance::query()->withoutGlobalScopes()->count());
    }

    // ───────────────────────── la modification

    public function test_la_gestion_corrige_le_responsable_sans_recreer_la_seance(): void
    {
        $seance = $this->creee($this->creer($this->admin, []));

        $this->modifier($this->coordinateur, $seance, ['responsable_id' => $this->deLaGrille->id])
            ->assertOk()->assertJsonPath('data.responsable_id', $this->deLaGrille->id);

        self::assertSame((int) $this->deLaGrille->id, (int) $seance->fresh()?->getAttribute('responsable_id'));
        $this->asTenant($this->deLaGrille)->getJson('/api/lms/seances/upcoming')->assertOk()
            ->assertJsonPath('data.*.id', [$seance->id]);
        $this->asTenant($this->formateur)->getJson('/api/lms/seances/upcoming')->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_la_modification_refuse_un_non_eligible_et_ne_change_rien(): void
    {
        $seance = $this->creee($this->creer($this->admin, []));

        $this->modifier($this->admin, $seance, ['titre' => 'Nouveau titre', 'responsable_id' => $this->dAilleurs->id])
            ->assertUnprocessable()->assertJsonPath('reason', self::NON_ELIGIBLE);

        $relue = $seance->fresh();
        self::assertSame((int) $this->formateur->id, (int) $relue?->getAttribute('responsable_id'));
        self::assertSame('TP de physique', $relue?->titre);
    }

    public function test_null_rend_la_seance_a_la_gestion(): void
    {
        $seance = $this->creee($this->creer($this->admin, []));

        $this->modifier($this->admin, $seance, ['responsable_id' => null])->assertOk();

        self::assertNull($seance->fresh()?->getAttribute('responsable_id'));
    }

    /** Le PUT ne change que ce qu'il reçoit : un responsable devenu non éligible reste en place. */
    public function test_un_put_sans_le_champ_ne_touche_pas_au_responsable(): void
    {
        $seance = $this->creee($this->creer($this->admin, []));
        $this->programme($this->classe, $this->matiere, $this->horsAffectation);

        $this->modifier($this->admin, $seance, ['titre' => 'TP de physique, partie 2'])->assertOk();

        self::assertSame((int) $this->formateur->id, (int) $seance->fresh()?->getAttribute('responsable_id'));
    }

    /** Le nouveau responsable est pris à ce créneau : c'est un conflit d'horaire, comme à la création. */
    public function test_changer_de_responsable_verifie_son_creneau(): void
    {
        $seance = $this->creee($this->creer($this->admin, []));
        $autreClasse = $this->classe($this->ecole, 'Terminale C');
        $this->programme($autreClasse, $this->matiere, $this->deLaGrille);
        $sienne = $this->creee($this->creer($this->deLaGrille, ['classe_id' => $autreClasse->id]));

        $this->modifier($this->admin, $seance, ['responsable_id' => $this->deLaGrille->id])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'seance_schedule_conflict')
            ->assertJsonPath('conflicts.0.id', $sienne->id);

        self::assertSame((int) $this->formateur->id, (int) $seance->fresh()?->getAttribute('responsable_id'));
    }

    public function test_l_enseignant_responsable_ne_confie_pas_sa_seance_a_un_autre(): void
    {
        $seance = $this->creee($this->creer($this->deLaGrille, []));

        $this->modifier($this->deLaGrille, $seance, ['responsable_id' => $this->formateur->id])
            ->assertUnprocessable()->assertJsonPath('reason', self::NON_ELIGIBLE);

        self::assertSame((int) $this->deLaGrille->id, (int) $seance->fresh()?->getAttribute('responsable_id'));
    }

    public function test_une_ecole_klassci_refuse_toujours_la_modification(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);
        $seance = Seance::factory()->for($klassci)->create(['date_seance' => '2027-01-05 09:00:00']);
        $enseignant = $this->membre($klassci, 'enseignant');

        $this->asTenant($this->membre($klassci, 'superAdmin'))
            ->putJson("/api/lms/seances/{$seance->id}", ['responsable_id' => $enseignant->id])
            ->assertForbidden()->assertJsonPath('reason', 'seance_managed_by_klassci');

        self::assertNull($seance->fresh()?->getAttribute('responsable_id'));
    }

    // ───────────────────────── outils

    private function enseignant(Institution $ecole, string $nom): User
    {
        $compte = $this->membre($ecole, 'enseignant');
        $compte->forceFill(['name' => $nom])->save();

        return $compte;
    }

    private function grille(Classe $classe, Matiere $matiere, User $enseignant, bool $enVigueur): void
    {
        $emploi = EmploiDuTemps::query()->withoutGlobalScopes()->create([
            'institution_id' => $classe->institution_id,
            'classe_id' => $classe->id,
            'titre' => 'Semaine type',
            'du' => '2026-09-01',
            'au' => '2027-07-31',
            'en_vigueur' => $enVigueur,
        ]);
        LigneEmploiDuTemps::query()->create([
            'emploi_du_temps_id' => $emploi->id,
            'jour' => 1,
            'debut' => '10:00:00',
            'fin' => '12:00:00',
            'matiere_id' => $matiere->id,
            'enseignant_id' => $enseignant->id,
            'type_seance' => null,
            'libelle' => null,
        ]);
    }

    private function couple(?Classe $classe = null, ?Matiere $matiere = null): string
    {
        return '?classe_id='.($classe ?? $this->classe)->id.'&matiere_id='.($matiere ?? $this->matiere)->id;
    }

    /**
     * @param  array<string, mixed>  $champs
     * @return TestResponse<JsonResponse>
     */
    private function creer(User $auteur, array $champs): TestResponse
    {
        return $this->asTenant($auteur)->postJson(self::CREER, $champs + [
            'titre' => 'TP de physique',
            'date_seance' => '2027-01-05T09:00:00+00:00',
            'fin_seance' => '2027-01-05T10:00:00+00:00',
            'classe_id' => $this->classe->id,
            'matiere_id' => $this->matiere->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $champs
     * @return TestResponse<JsonResponse>
     */
    private function modifier(User $acteur, Seance $seance, array $champs): TestResponse
    {
        return $this->asTenant($acteur)->putJson("/api/lms/seances/{$seance->id}", $champs);
    }

    /** @param  TestResponse<JsonResponse>  $reponse */
    private function creee(TestResponse $reponse): Seance
    {
        $reponse->assertCreated();
        $seance = Seance::query()->withoutGlobalScopes()->find($reponse->json('data.id'));
        self::assertInstanceOf(Seance::class, $seance);

        return $seance;
    }
}
