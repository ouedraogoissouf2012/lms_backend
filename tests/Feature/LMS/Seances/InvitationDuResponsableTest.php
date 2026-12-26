<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Seances;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\KlassciProxyService;
use App\Services\SeanceDetailQueryService;
use App\Services\Seances\LocalSeanceCreator;
use App\Services\Seances\StudentClassesSeancesFetcher;
use App\Services\Seances\TeachingSeancesFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1941, point 2 : `enseignant.activation_en_attente`, le sens de `UserListPresenter` (le compte attend
 * son activation par lien). TOUJOURS présent quand `enseignant` est un objet :
 * - un booléen pour la gestion d'une école autonome, qui peut renvoyer le lien ;
 * - `null` pour tout autre lecteur, sans responsable, et dans une école KLASSCI.
 *
 * La clé est vérifiée PRÉSENTE avant sa valeur : une clé absente se lit aussi `null`.
 */
final class InvitationDuResponsableTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const NOVEMBRE = '/api/lms/seances?du=2026-11-01&au=2026-11-30';

    private const A_VENIR = '/api/lms/seances/upcoming';

    private const JETON = 'jeton-klassci-1941';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Carbon::setTestNow('2026-11-10 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function gestion(): iterable
    {
        yield 'coordinateur' => ['coordinateur'];
        yield 'admin' => ['admin'];
    }

    /** La plage, `upcoming` et le détail : en attente, puis activé. */
    #[DataProvider('gestion')]
    public function test_la_gestion_lit_l_invitation_du_responsable(string $role): void
    {
        $ecole = $this->ecole();
        $responsable = $this->membre($ecole, 'enseignant');
        $responsable->forceFill(['activation_en_attente' => true])->save();
        $seance = $this->seance($this->classe($ecole, '6e A'), $responsable, '2026-11-12 09:00:00');
        $gestion = $this->membre($ecole, $role);

        self::assertTrue($this->invitation($this->asTenant($gestion)->getJson(self::NOVEMBRE), 'data.0.enseignant'));
        self::assertTrue($this->invitation($this->asTenant($gestion)->getJson(self::A_VENIR), 'data.0.enseignant'));
        self::assertTrue($this->invitation($this->asTenant($gestion)->getJson($this->detail($seance)), 'data.seance.enseignant'));

        $responsable->forceFill(['activation_en_attente' => false])->save();

        self::assertFalse($this->invitation($this->asTenant($gestion)->getJson(self::NOVEMBRE), 'data.0.enseignant'));
        self::assertFalse($this->invitation($this->asTenant($gestion)->getJson(self::A_VENIR), 'data.0.enseignant'));
        self::assertFalse($this->invitation($this->asTenant($gestion)->getJson($this->detail($seance)), 'data.seance.enseignant'));
    }

    /** L'enseignant et l'élève lisent la carte sans l'état du compte d'un autre : `null`. */
    public function test_les_autres_lecteurs_lisent_null(): void
    {
        $ecole = $this->ecole();
        $classe = $this->classe($ecole, '6e A');
        $responsable = $this->membre($ecole, 'enseignant');
        $responsable->forceFill(['activation_en_attente' => true])->save();
        $eleve = $this->membre($ecole, 'etudiant');
        $this->inscrire($eleve, $classe, 'actif');
        $seance = $this->seance($classe, $responsable, '2026-11-12 09:00:00');

        self::assertNull($this->invitation($this->asTenant($responsable)->getJson(self::NOVEMBRE), 'data.0.enseignant'));
        self::assertNull($this->invitation($this->asTenant($responsable)->getJson('/api/lms/seances/my-teaching'), 'data.0.enseignant'));
        self::assertNull($this->invitation($this->asTenant($responsable)->getJson($this->detail($seance)), 'data.seance.enseignant'));
        self::assertNull($this->invitation($this->asTenant($eleve)->getJson(self::NOVEMBRE), 'data.0.enseignant'));
        self::assertNull($this->invitation($this->asTenant($eleve)->getJson('/api/lms/seances/my-classes'), 'data.0.enseignant'));
    }

    /** Une séance miroir d'une école basculée n'a ni responsable ni auteur : aucun compte, `null`. */
    public function test_sans_responsable_null(): void
    {
        $basculee = $this->ecole();
        Seance::factory()->create(['institution_id' => $basculee->id, 'enseignant_nom' => 'Awa Koné', 'date_seance' => '2026-11-12 08:00:00']);

        $reponse = $this->asTenant($this->membre($basculee, 'coordinateur'))->getJson(self::NOVEMBRE);

        $reponse->assertJsonPath('data.0.enseignant.id', null);
        self::assertNull($this->invitation($reponse, 'data.0.enseignant'));
    }

    /** École KLASSCI, gestion : le miroir local (`SeanceIdentite::klassci`). */
    public function test_klassci_la_gestion_lit_null(): void
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);
        $coordinateur = $this->membre($ecole, 'coordinateur');
        $coordinateur->forceFill(['klassci_token' => self::JETON])->save();
        Seance::factory()->forInstitution($ecole)->create(['date_seance' => '2026-11-12 08:00:00', 'enseignant_nom' => 'Awa Koné']);

        self::assertNull($this->invitation($this->asTenant($coordinateur)->getJson(self::NOVEMBRE), 'data.0.enseignant'));
        self::assertNull($this->invitation($this->asTenant($coordinateur)->getJson(self::A_VENIR), 'data.0.enseignant'));
    }

    /** École KLASSCI : l'emploi du temps de l'enseignant et celui de l'élève. */
    public function test_klassci_les_emplois_du_temps_rendent_null(): void
    {
        [$enseignant, $eleve] = $this->ecoleKlassci();
        $this->emploiDuTemps(['enseignant' => ['id' => 77, 'nom' => 'Awa Koné']]);

        $deLEnseignant = app(TeachingSeancesFetcher::class)->fetch($enseignant, self::JETON, '2026-11-01', '2026-11-30');
        $deLEleve = app(StudentClassesSeancesFetcher::class)->fetch($eleve, self::JETON, '2026-11-01', '2026-11-30');

        self::assertInstanceOf(Collection::class, $deLEleve);
        foreach ([$deLEnseignant->first(), $deLEleve->first()] as $carte) {
            self::assertIsArray($carte);
            self::assertIsArray($carte['enseignant'] ?? null);
            self::assertArrayHasKey('activation_en_attente', $carte['enseignant']);
            self::assertNull($carte['enseignant']['activation_en_attente']);
        }
    }

    /** École KLASSCI, détail : la séance telle que KLASSCI la rend. */
    public function test_klassci_le_detail_de_klassci_rend_null(): void
    {
        [$enseignant] = $this->ecoleKlassci();
        // Sans classe : le détail ne lit pas les élèves dans KLASSCI.
        $this->emploiDuTemps(['enseignant' => ['id' => 77, 'nom' => 'Awa Koné'], 'classe' => null]);

        $detail = app(SeanceDetailQueryService::class)->getSeanceDetailsArray(5001, $enseignant);

        self::assertIsArray($detail['seance']['enseignant'] ?? null);
        self::assertArrayHasKey('activation_en_attente', $detail['seance']['enseignant']);
        self::assertNull($detail['seance']['enseignant']['activation_en_attente']);
    }

    /** École KLASSCI, détail : KLASSCI ne rend pas la séance, la ligne locale la décrit. */
    public function test_klassci_le_detail_de_la_ligne_locale_rend_null(): void
    {
        [$enseignant] = $this->ecoleKlassci();
        $this->emploiDuTemps(vide: true);

        $repli = app(SeanceDetailQueryService::class)->getSeanceDetailsArray(5001, $enseignant);

        self::assertIsArray($repli['seance']['enseignant'] ?? null, 'la ligne locale décrit la séance');
        self::assertArrayHasKey('activation_en_attente', $repli['seance']['enseignant']);
        self::assertNull($repli['seance']['enseignant']['activation_en_attente']);
    }

    // ───────────────────────── outils

    /** La valeur, après avoir vérifié que la clé est là. */
    private function invitation(TestResponse $reponse, string $enseignant): mixed
    {
        $reponse->assertOk();
        $bloc = $reponse->json($enseignant);
        self::assertIsArray($bloc, $enseignant.' est un objet');
        self::assertArrayHasKey('activation_en_attente', $bloc, $enseignant.' porte la clé');

        return $bloc['activation_en_attente'];
    }

    private function detail(Seance $seance): string
    {
        return "/api/lms/seances/{$seance->id}/details";
    }

    private function seance(Classe $classe, User $auteur, string $quand): Seance
    {
        return app(LocalSeanceCreator::class)->create($auteur, [
            'titre' => 'Cours', 'date_seance' => $quand, 'matiere_nom' => 'Maths',
            'classe_nom' => $classe->libelle, 'classe_id' => $classe->id,
        ]);
    }

    /** @return array{0: User, 1: User} L'enseignant et l'élève d'une école KLASSCI, et la copie locale de la séance 5001. */
    private function ecoleKlassci(): array
    {
        $ecole = Institution::factory()->create(['mode' => InstitutionMode::Klassci]);
        $enseignant = User::factory()->create([
            'institution_id' => $ecole->id, 'role' => 'enseignant', 'klassci_id' => 777, 'klassci_enseignant_id' => 777, 'klassci_token' => self::JETON,
        ]);
        $eleve = User::factory()->create(['institution_id' => $ecole->id, 'role' => 'etudiant', 'klassci_id' => 888, 'klassci_token' => self::JETON]);
        Seance::factory()->forInstitution($ecole)->withVisio()->create([
            'klassci_seance_id' => 5001, 'klassci_classe_id' => 101, 'klassci_matiere_id' => 11, 'klassci_enseignant_id' => 777,
            'enseignant_nom' => 'Awa Koné', 'date_seance' => '2026-11-12 10:00:00', 'is_active' => true,
        ]);

        return [$enseignant, $eleve];
    }

    /** @param  array<string, mixed>  $enPlus  champs ajoutés à la séance 5001 de KLASSCI */
    private function emploiDuTemps(array $enPlus = [], bool $vide = false): void
    {
        $seance = $enPlus + [
            'id' => 5001,
            'matiere' => ['id' => 11],
            'classe' => ['id' => 101, 'nom' => 'Classe 101'],
            'programmation' => ['date_seance' => '2026-11-12', 'heure_debut' => '2026-11-12T10:00:00.000000Z', 'heure_fin' => '2026-11-12T12:00:00.000000Z'],
        ];
        $this->mock(KlassciProxyService::class, function (MockInterface $mock) use ($seance, $vide): void {
            $mock->shouldReceive('requestWithUserToken')->with(self::JETON, 'me/teacher-dashboard', 'GET')
                ->andReturn(['data' => ['matieres' => [['id' => 11, 'nom' => 'Maths']]]]);
            $mock->shouldReceive('requestWithUserToken')->with(self::JETON, 'me/dashboard', 'GET')
                ->andReturn(['data' => ['classe' => ['id' => 101], 'cours' => [['id' => 11, 'nom' => 'Maths']]]]);
            $mock->shouldReceive('getEmploiTemps')->andReturn(['data' => $vide ? [] : [$seance]]);
            $mock->shouldReceive('fetchManyClassesDetails')->andReturn([]);
        });
    }
}
