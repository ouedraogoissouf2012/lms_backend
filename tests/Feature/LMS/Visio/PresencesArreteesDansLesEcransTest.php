<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\KlassciProxyService;
use App\Services\Matiere\MatiereSeancesFetcher;
use App\Services\SeanceDetailQueryService;
use App\Services\Seances\LocalSeanceLookup;
use App\Services\Seances\TeachingSeancesFetcher;
use App\Services\Seances\UpcomingSeanceLocalOverlay;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1888 (volet écran front#814) — chaque réponse qui nourrit un bouton « Démarrer » dit si les présences de la visio
 * sont arrêtées : `visio.presences_arretees` (imbriqué) et `visio_presences_arretees` (plat), d'un SEUL calcul
 * (`OuvertureDeLaVisio::presencesArretees`). Le détail ferme `window.can_start` : l'écran n'offre plus ce que
 * `start-visio` refuserait (409 `visio_consignee`).
 *
 * Une projection par test, dans les deux volets : école du LMS (carte et calendrier, détail) et école KLASSCI (carte et
 * calendrier de l'enseignant, à venir de la classe, matière, détail). Chaque test garde un témoin non arrêté.
 */
final class PresencesArreteesDansLesEcransTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const JETON = 'jeton-klassci';

    private const ARRETEE = 5001;

    private const OUVERTE = 5002;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        $this->travelTo(Carbon::parse('2026-12-14 10:30:00', 'UTC'));
    }

    /** École du LMS, détail : le drapeau, et `can_start` faux une fois les présences arrêtées. */
    public function test_ecole_du_lms_le_detail_ferme_le_demarrage_apres_l_arret(): void
    {
        $ecole = Institution::factory()->standalone()->create();
        $gestion = User::factory()->create(['institution_id' => $ecole->id, 'role' => 'coordinateur']);
        $arretee = $this->seanceLocale($ecole, $gestion, '2026-12-14 09:00:00');
        $ouverte = $this->seanceLocale($ecole, $gestion, null);

        $arret = $this->asTenant($gestion)->getJson("/api/lms/seances/{$arretee->id}/details")->assertOk();
        $temoin = $this->asTenant($gestion)->getJson("/api/lms/seances/{$ouverte->id}/details")->assertOk();

        self::assertTrue($arret->json('data.visio.presences_arretees'));
        self::assertFalse($arret->json('data.visio.window.can_start'), 'présences arrêtées : plus de démarrage');
        self::assertFalse($temoin->json('data.visio.presences_arretees'));
        self::assertTrue($temoin->json('data.visio.window.can_start'), 'témoin : la fenêtre est ouverte');
    }

    /** École du LMS, carte et calendrier de l'enseignant (`SeanceCalendarProjection`) : plat et imbriqué. */
    public function test_ecole_du_lms_la_liste_de_l_enseignant_porte_le_drapeau(): void
    {
        $ecole = Institution::factory()->standalone()->create();
        $enseignant = User::factory()->create(['institution_id' => $ecole->id, 'role' => 'enseignant']);
        $arretee = $this->seanceLocale($ecole, $enseignant, '2026-12-14 09:00:00');
        $ouverte = $this->seanceLocale($ecole, $enseignant, null);

        $lignes = collect($this->asTenant($enseignant)->getJson('/api/lms/seances/my-teaching')->assertOk()->json('data'));

        $this->assertDrapeau($lignes->firstWhere('id', $arretee->id), true, imbrique: true);
        $this->assertDrapeau($lignes->firstWhere('id', $ouverte->id), false, imbrique: true);
    }

    /** École KLASSCI, carte et calendrier de l'enseignant (`TeachingSeancesFetcher`). */
    public function test_ecole_klassci_la_liste_de_l_enseignant_porte_le_drapeau(): void
    {
        Queue::fake();
        [$enseignant] = $this->ecoleKlassci();
        $this->emploiDuTemps();

        $lignes = app(TeachingSeancesFetcher::class)->fetch($enseignant, self::JETON, '2026-12-01', '2026-12-31');

        $this->assertDrapeau($lignes->firstWhere('id', self::ARRETEE), true, imbrique: true);
        $this->assertDrapeau($lignes->firstWhere('id', self::OUVERTE), false, imbrique: true);
    }

    /** École KLASSCI, séances à venir de la classe (`UpcomingSeanceLocalOverlay`). */
    public function test_ecole_klassci_les_seances_a_venir_portent_le_drapeau(): void
    {
        $this->ecoleKlassci();
        $lookup = new LocalSeanceLookup;
        $lookup->preload([self::ARRETEE, self::OUVERTE], null);

        $lignes = app(UpcomingSeanceLocalOverlay::class)->apply(collect([['id' => self::ARRETEE], ['id' => self::OUVERTE]]), $lookup);

        $this->assertDrapeau($lignes->firstWhere('id', self::ARRETEE), true, imbrique: false);
        $this->assertDrapeau($lignes->firstWhere('id', self::OUVERTE), false, imbrique: false);
    }

    /** École KLASSCI, séances d'une matière (`MatiereSeancesFetcher`). */
    public function test_ecole_klassci_les_seances_d_une_matiere_portent_le_drapeau(): void
    {
        [$enseignant] = $this->ecoleKlassci();
        $this->emploiDuTemps();

        $lignes = collect(app(MatiereSeancesFetcher::class)->fetchSeancesForUser($enseignant, 11, self::JETON, [])['seances_enrichies']);

        $this->assertDrapeau($lignes->firstWhere('id', self::ARRETEE), true, imbrique: false);
        $this->assertDrapeau($lignes->firstWhere('id', self::OUVERTE), false, imbrique: false);
    }

    /** École KLASSCI, détail (`SeanceDetailQueryService`) : le drapeau, et `can_start` faux une fois les présences arrêtées. */
    public function test_ecole_klassci_le_detail_ferme_le_demarrage_apres_l_arret(): void
    {
        [$enseignant] = $this->ecoleKlassci();
        $this->emploiDuTemps(avecClasse: false); // sans classe : le détail ne lit pas les élèves dans KLASSCI
        $service = app(SeanceDetailQueryService::class);

        $arret = $service->getSeanceDetailsArray(self::ARRETEE, $enseignant);
        $temoin = $service->getSeanceDetailsArray(self::OUVERTE, $enseignant);

        self::assertTrue($arret['visio']['presences_arretees'] ?? null);
        self::assertFalse($arret['visio']['window']['can_start'] ?? null, 'présences arrêtées : plus de démarrage');
        self::assertFalse($temoin['visio']['presences_arretees'] ?? null);
        self::assertTrue($temoin['visio']['window']['can_start'] ?? null, 'témoin : la fenêtre est ouverte');
    }

    /** @param  array<string, mixed>|null  $ligne */
    private function assertDrapeau(?array $ligne, bool $attendu, bool $imbrique): void
    {
        self::assertIsArray($ligne, 'la séance est dans la réponse');
        self::assertSame($attendu, $ligne['visio_presences_arretees'] ?? null, 'champ plat');
        if ($imbrique) {
            self::assertSame($attendu, $ligne['visio']['presences_arretees'] ?? null, 'champ imbriqué');
        }
    }

    /** Une séance locale de ce matin (10:00, fin estimée 12:00), visio terminée, présences arrêtées ou non. */
    private function seanceLocale(Institution $ecole, User $auteur, ?string $consigneesLe): Seance
    {
        return Seance::factory()->for($ecole)->withVisio()->create([
            'date_seance' => '2026-12-14 10:00:00', 'is_active' => true, 'created_by' => $auteur->id,
            'visio_status' => 'terminee', 'visio_started_at' => '2026-12-14 10:00:00', 'visio_ended_at' => '2026-12-14 10:10:00',
            'presences_consignees_at' => $consigneesLe, 'klassci_seance_id' => null, 'klassci_enseignant_id' => null,
            'klassci_classe_id' => null, 'klassci_matiere_id' => null,
        ]);
    }

    /** @return array{0: User} L'enseignant, et les deux lignes locales des séances KLASSCI (l'une arrêtée). */
    private function ecoleKlassci(): array
    {
        $ecole = Institution::factory()->create();
        $enseignant = User::factory()->create([
            'institution_id' => $ecole->id, 'role' => 'enseignant', 'klassci_id' => 777, 'klassci_token' => self::JETON,
        ]);
        foreach ([self::ARRETEE => '2026-12-14 09:00:00', self::OUVERTE => null] as $id => $consigneesLe) {
            Seance::factory()->forInstitution($ecole)->withVisio()->create([
                'klassci_seance_id' => $id, 'klassci_classe_id' => 101, 'klassci_matiere_id' => 11, 'is_active' => true,
                'visio_status' => 'terminee', 'presences_consignees_at' => $consigneesLe,
            ]);
        }

        return [$enseignant];
    }

    /** L'emploi du temps KLASSCI, forme réelle, des deux séances de ce matin. */
    private function emploiDuTemps(bool $avecClasse = true): void
    {
        $this->mock(KlassciProxyService::class, function (MockInterface $mock) use ($avecClasse): void {
            $mock->shouldReceive('requestWithUserToken')->with(self::JETON, 'me/teacher-dashboard', 'GET')
                ->andReturn(['data' => ['matieres' => [['id' => 11, 'nom' => 'Maths']]]]);
            $mock->shouldReceive('getEmploiTemps')->andReturn(['data' => array_map(
                fn (int $id): array => ($avecClasse ? [] : ['classe' => null]) + $this->seanceKlassci($id),
                [self::ARRETEE, self::OUVERTE],
            )]);
            $mock->shouldReceive('fetchManyClassesDetails')->andReturn([]);
        });
    }

    /** @return array<string, mixed> */
    private function seanceKlassci(int $id): array
    {
        return [
            'id' => $id,
            'matiere' => ['id' => 11],
            'classe' => ['id' => 101, 'nom' => 'Classe 101'],
            'programmation' => [
                'date_seance' => '2026-12-14',
                'heure_debut' => '2026-12-14T10:00:00.000000Z',
                'heure_fin' => '2026-12-14T12:00:00.000000Z',
            ],
        ];
    }
}
