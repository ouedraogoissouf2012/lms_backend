<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Seances;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\KlassciProxyService;
use App\Services\Seances\LocalSeanceCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1941, point 1 : `GET /lms/seances?du=…&au=…` rend TOUTES les séances de la plage, passées
 * comprises, avec ou sans visio, dans la carte d'`upcoming`, et les bornes appliquées dans `meta`.
 * `upcoming` ne change pas : la séance terminée n'y est toujours pas.
 *
 * « Maintenant » est le 10/11/2026 à 8 h : la plage du 1er au 10 novembre est passée, sauf la fin
 * de sa dernière journée.
 */
final class SeancesDeLaPlageTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const PLAGE = '/api/lms/seances';

    private const NOVEMBRE = '?du=2026-11-01&au=2026-11-10';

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

    // ───────────────────────── école créée depuis le LMS

    public function test_la_plage_rend_ses_seances_passees_avec_ou_sans_visio_et_ses_bornes(): void
    {
        [$ecole, $sansVisio, $avecVisio, $ceMatin] = $this->novembre();

        $reponse = $this->asTenant($this->membre($ecole, 'coordinateur'))->getJson(self::PLAGE.self::NOVEMBRE)->assertOk();

        $reponse->assertJsonPath('success', true)
            ->assertJsonPath('data.*.id', [$sansVisio->id, $avecVisio->id, $ceMatin->id])
            ->assertJsonPath('data.0.visio_enabled', false)
            ->assertJsonPath('data.1.visio_enabled', true)
            ->assertJsonPath('data.1.visio_status', 'terminee');
        self::assertSame([
            'total_seances' => 3,
            'date_debut' => '2026-11-01',
            'date_fin' => '2026-11-10',
            'filtres' => ['teacher_id' => null, 'classe_id' => null, 'type' => null],
        ], $reponse->json('meta'));
    }

    /** Les mêmes séances : `upcoming` part d'aujourd'hui et retire la séance déjà terminée, comme avant. */
    public function test_upcoming_ne_change_pas(): void
    {
        [$ecole, , , , $demain] = $this->novembre();

        $reponse = $this->asTenant($this->membre($ecole, 'coordinateur'))->getJson(self::A_VENIR)->assertOk();

        $reponse->assertJsonPath('data.*.id', [$demain->id])
            ->assertJsonPath('meta.date_debut', '2026-11-10')
            ->assertJsonPath('meta.date_fin', '2026-12-10');
    }

    public function test_une_plage_de_92_jours_exactement_est_lue(): void
    {
        $ecole = $this->ecole();
        $premierJour = $this->seance($this->classe($ecole, '6e A'), $this->membre($ecole, 'enseignant'), '2026-08-10 09:00:00');

        $this->asTenant($this->membre($ecole, 'coordinateur'))
            ->getJson(self::PLAGE.'?du=2026-08-10&au=2026-11-10')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$premierJour->id])
            ->assertJsonPath('meta.date_debut', '2026-08-10')
            ->assertJsonPath('meta.date_fin', '2026-11-10');
    }

    public static function plagesRefusees(): iterable
    {
        yield 'au avant du' => ['du=2026-11-10&au=2026-11-09', 'au'];
        yield '93 jours' => ['du=2026-08-10&au=2026-11-11', 'au'];
        yield 'du absent' => ['au=2026-11-10', 'du'];
        yield 'au absent' => ['du=2026-11-01', 'au'];
        yield 'du hors format' => ['du=01/11/2026&au=2026-11-10', 'du'];
        yield 'du impossible' => ['du=2026-13-45&au=2026-11-10', 'du'];
        yield 'au impossible' => ['du=2026-11-01&au=2026-11-31', 'au'];
        yield 'type hors liste' => ['du=2026-11-01&au=2026-11-10&type=atelier', 'type'];
        yield 'classe non entiere' => ['du=2026-11-01&au=2026-11-10&classe_id=abc', 'classe_id'];
        yield 'enseignant non entier' => ['du=2026-11-01&au=2026-11-10&teacher_id=abc', 'teacher_id'];
    }

    #[DataProvider('plagesRefusees')]
    public function test_une_plage_invalide_est_refusee_sur_son_champ(string $requete, string $champ): void
    {
        $ecole = $this->ecole();

        $this->asTenant($this->membre($ecole, 'coordinateur'))
            ->getJson(self::PLAGE.'?'.$requete)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$champ]);
    }

    public function test_chaque_ecole_ne_lit_que_ses_seances(): void
    {
        $a = $this->ecole();
        $b = $this->ecole();
        $deA = $this->seance($this->classe($a, '6e A'), $this->membre($a, 'enseignant'), '2026-11-03 09:00:00');
        $deB = $this->seance($this->classe($b, '6e A'), $this->membre($b, 'enseignant'), '2026-11-03 09:00:00');

        $this->asTenant($this->membre($a, 'coordinateur'))->getJson(self::PLAGE.self::NOVEMBRE)
            ->assertOk()->assertJsonPath('data.*.id', [$deA->id]);
        $this->asTenant($this->membre($b, 'coordinateur'))->getJson(self::PLAGE.self::NOVEMBRE)
            ->assertOk()->assertJsonPath('data.*.id', [$deB->id]);
    }

    /** Les filtres d'`upcoming` : la classe, le type, l'enseignant (pour la gestion) ; `meta` les rend. */
    public function test_les_filtres_s_appliquent_a_la_plage(): void
    {
        $ecole = $this->ecole();
        $classe = $this->classe($ecole, '6e A');
        $lui = $this->membre($ecole, 'enseignant');
        $gardee = $this->seance($classe, $lui, '2026-11-03 09:00:00');
        $gardee->forceFill(['type_seance' => 'td'])->save();
        $this->seance($classe, $lui, '2026-11-04 09:00:00')->forceFill(['type_seance' => 'cm'])->save();
        $this->seance($this->classe($ecole, '6e B'), $lui, '2026-11-05 09:00:00')->forceFill(['type_seance' => 'td'])->save();
        $this->seance($classe, $this->membre($ecole, 'enseignant'), '2026-11-06 09:00:00')->forceFill(['type_seance' => 'td'])->save();

        $reponse = $this->asTenant($this->membre($ecole, 'admin'))
            ->getJson(self::PLAGE.self::NOVEMBRE.'&classe_id='.$classe->id.'&type=td&teacher_id='.$lui->id)
            ->assertOk();

        $reponse->assertJsonPath('data.*.id', [$gardee->id]);
        self::assertSame(['teacher_id' => $lui->id, 'classe_id' => $classe->id, 'type' => 'td'], $reponse->json('meta.filtres'));
    }

    /** Tous les rôles, comme `upcoming` : chacun dans ce qu'il voit déjà (D119). */
    public function test_l_enseignant_et_l_eleve_lisent_leurs_seances_passees(): void
    {
        $ecole = $this->ecole();
        $classe = $this->classe($ecole, '6e A');
        $lui = $this->membre($ecole, 'enseignant');
        $eleve = $this->membre($ecole, 'etudiant');
        $this->inscrire($eleve, $classe, 'actif');
        $sienne = $this->seance($classe, $lui, '2026-11-03 09:00:00');
        $autre = $this->seance($this->classe($ecole, '6e B'), $this->membre($ecole, 'enseignant'), '2026-11-04 09:00:00');

        $this->asTenant($lui)->getJson(self::PLAGE.self::NOVEMBRE)->assertOk()->assertJsonPath('data.*.id', [$sienne->id]);
        $this->asTenant($eleve)->getJson(self::PLAGE.self::NOVEMBRE)->assertOk()->assertJsonPath('data.*.id', [$sienne->id]);
        $this->asTenant($this->membre($ecole, 'coordinateur'))->getJson(self::PLAGE.self::NOVEMBRE)
            ->assertOk()->assertJsonPath('data.*.id', [$sienne->id, $autre->id]);
    }

    public function test_la_route_v1_est_la_meme(): void
    {
        [$ecole, $sansVisio, $avecVisio, $ceMatin] = $this->novembre();

        $this->asTenant($this->membre($ecole, 'coordinateur'))
            ->getJson('/api/v1/lms/seances'.self::NOVEMBRE)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$sansVisio->id, $avecVisio->id, $ceMatin->id]);
    }

    public function test_sans_compte_401(): void
    {
        $this->getJson(self::PLAGE.self::NOVEMBRE)->assertUnauthorized();
    }

    // ───────────────────────── école créée depuis KLASSCI

    /** La gestion lit les séances miroirs de la plage, passées comprises, avec ou sans visio. */
    public function test_klassci_la_gestion_lit_le_miroir_de_la_plage(): void
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);
        $coordinateur = $this->membre($ecole, 'coordinateur');
        $coordinateur->forceFill(['klassci_token' => self::JETON])->save();
        $sansVisio = Seance::factory()->forInstitution($ecole)->create(['date_seance' => '2026-11-03 08:00:00']);
        $avecVisio = Seance::factory()->forInstitution($ecole)->visioEnded()->create(['date_seance' => '2026-11-05 08:00:00']);
        Seance::factory()->forInstitution($ecole)->create(['date_seance' => '2026-11-11 08:00:00']);
        Seance::factory()->forInstitution($this->ecole(InstitutionMode::Klassci))->create(['date_seance' => '2026-11-04 08:00:00']);

        $reponse = $this->asTenant($coordinateur)->getJson(self::PLAGE.self::NOVEMBRE)->assertOk();

        $reponse->assertJsonPath('data.*.id', [$sansVisio->klassci_seance_id, $avecVisio->klassci_seance_id])
            ->assertJsonPath('meta.date_debut', '2026-11-01')
            ->assertJsonPath('meta.date_fin', '2026-11-10');
    }

    /** L'enseignant : l'emploi du temps KLASSCI est lu SUR LA PLAGE, et ses séances passées sont rendues. */
    public function test_klassci_l_enseignant_lit_l_emploi_du_temps_de_la_plage(): void
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);
        $enseignant = User::factory()->create([
            'institution_id' => $ecole->id, 'role' => 'enseignant', 'klassci_id' => 777, 'klassci_token' => self::JETON,
        ]);
        // La copie locale de la première : sa visio a eu lieu.
        Seance::factory()->forInstitution($ecole)->visioEnded()->create([
            'klassci_seance_id' => 9001, 'klassci_matiere_id' => 11, 'klassci_classe_id' => 101, 'date_seance' => '2026-11-03 10:00:00',
        ]);
        $this->mock(KlassciProxyService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('requestWithUserToken')->with(self::JETON, 'me/teacher-dashboard', 'GET')
                ->andReturn(['data' => ['matieres' => [['id' => 11, 'nom' => 'Maths']]]]);
            $mock->shouldReceive('getEmploiTemps')->once()
                ->with(self::JETON, ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-10'])
                ->andReturn(['data' => [self::seanceKlassci(9001, '2026-11-03'), self::seanceKlassci(9002, '2026-11-05')]]);
        });

        $reponse = $this->asTenant($enseignant)->getJson(self::PLAGE.self::NOVEMBRE)->assertOk();

        $cartes = collect($reponse->json('data'));
        self::assertEqualsCanonicalizing([9001, 9002], $cartes->pluck('id')->all());
        self::assertTrue($cartes->firstWhere('id', 9001)['visio_enabled'] ?? null);
        self::assertFalse($cartes->firstWhere('id', 9002)['visio_enabled'] ?? null);
        $reponse->assertJsonPath('meta.date_debut', '2026-11-01')->assertJsonPath('meta.date_fin', '2026-11-10');
    }

    public function test_klassci_sans_jeton_personnel_401(): void
    {
        $this->asTenant($this->membre($this->ecole(InstitutionMode::Klassci), 'coordinateur'))
            ->getJson(self::PLAGE.self::NOVEMBRE)
            ->assertUnauthorized();
    }

    // ───────────────────────── outils

    /**
     * Une école et ses séances de novembre : la veille de la plage, deux passées (sans puis avec
     * visio), une de ce matin déjà terminée, une du lendemain de la plage.
     *
     * @return array{0: Institution, 1: Seance, 2: Seance, 3: Seance, 4: Seance}
     */
    private function novembre(): array
    {
        $ecole = $this->ecole();
        $classe = $this->classe($ecole, '6e A');
        $auteur = $this->membre($ecole, 'enseignant');
        $this->seance($classe, $auteur, '2026-10-31 09:00:00');
        $sansVisio = $this->seance($classe, $auteur, '2026-11-03 09:30:00');
        $avecVisio = $this->seance($classe, $auteur, '2026-11-05 10:00:00');
        $avecVisio->forceFill([
            'visio_enabled' => true, 'visio_type' => 'jitsi', 'visio_status' => 'terminee',
            'visio_started_at' => '2026-11-05 10:00:00', 'visio_ended_at' => '2026-11-05 11:00:00',
        ])->save();
        // 5 h, fin supposée à 7 h : terminée avant « maintenant ».
        $ceMatin = $this->seance($classe, $auteur, '2026-11-10 05:00:00');
        $demain = $this->seance($classe, $auteur, '2026-11-11 09:00:00');

        return [$ecole, $sansVisio, $avecVisio, $ceMatin, $demain];
    }

    private function seance(Classe $classe, User $auteur, string $quand): Seance
    {
        return app(LocalSeanceCreator::class)->create($auteur, [
            'titre' => 'Cours',
            'date_seance' => $quand,
            'matiere_nom' => 'Maths',
            'classe_nom' => $classe->libelle,
            'classe_id' => $classe->id,
        ]);
    }

    /** @return array<string, mixed> Une séance de l'emploi du temps KLASSCI, forme réelle. */
    private static function seanceKlassci(int $id, string $jour): array
    {
        return [
            'id' => $id,
            'matiere' => ['id' => 11],
            'classe' => ['id' => 101, 'nom' => 'Classe 101'],
            'programmation' => [
                'date_seance' => $jour,
                'heure_debut' => $jour.'T10:00:00.000000Z',
                'heure_fin' => $jour.'T12:00:00.000000Z',
            ],
        ];
    }
}
