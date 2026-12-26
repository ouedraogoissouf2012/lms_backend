<?php

declare(strict_types=1);

namespace Tests\Feature\Seances;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\KlassciProxyService;
use App\Services\Seances\ManagerSeancesLocalFetcher;
use App\Services\Seances\StudentClassesSeancesFetcher;
use App\Services\Seances\UpcomingSeanceMapper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #913 (R5) — école KLASSCI : une séance n'y est JAMAIS facultative. KLASSCI ne connaît pas
 * ce drapeau, et le LMS n'y écrit aucune séance (#1121, #1182) : la création et la
 * modification restent refusées, drapeau compris, et chaque projection du volet rend
 * `false`, même face à une charge ou à une ligne miroir qui diraient le contraire (une
 * école basculée de l'autonomie vers KLASSCI garde ses lignes).
 *
 * Le volet autonome : {@see SeanceFacultativeTest}. Jeton Bearer RÉEL, par `asTenant()`.
 */
final class SeanceFacultativeKlassciTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const TOKEN = 'jeton-klassci';

    private Institution $ecole;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 07:00:00');
        $this->disableKlassciMiddleware();
        $this->ecole = Institution::factory()->create(['mode' => InstitutionMode::Klassci]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_la_creation_reste_refusee_drapeau_compris(): void
    {
        $this->asTenant($this->enseignant())->postJson('/api/lms/seances', [
            'titre' => 'Séance',
            'date_seance' => '2026-12-02T08:00:00+00:00',
            'facultative' => true,
        ])->assertForbidden()->assertJsonPath('reason', 'seance_managed_by_klassci');

        $this->assertSame(0, Seance::query()->withoutGlobalScopes()->count());
    }

    public function test_la_modification_reste_refusee_drapeau_compris(): void
    {
        $seance = $this->miroir(900_201, ['date_seance' => '2026-12-02 08:00:00']);

        $this->asTenant($this->enseignant())
            ->patchJson('/api/lms/seances/'.$seance->id, ['facultative' => true])
            ->assertForbidden()
            ->assertJsonPath('reason', 'seance_managed_by_klassci');

        $this->assertSame(0, (int) DB::table('seances')->where('id', $seance->id)->value('facultative'));
    }

    public function test_la_liste_de_la_gestion_ne_rend_jamais_une_seance_facultative(): void
    {
        $this->miroir(900_202, ['date_seance' => '2026-12-02 08:00:00', 'facultative' => true]);
        $gestion = User::factory()->coordinator()->for($this->ecole)->create();

        $seances = app(ManagerSeancesLocalFetcher::class)->fetch($gestion, '2026-12-01', '2026-12-31', null, null);

        $this->assertSame([900_202 => false], $seances->pluck('facultative', 'id')->all());
    }

    public function test_les_seances_de_l_apprenant_ne_sont_jamais_facultatives(): void
    {
        $this->miroir(900_301, ['facultative' => true]);
        $apprenant = User::factory()->student()->for($this->ecole)->create([
            'klassci_id' => 555,
            'klassci_token' => self::TOKEN,
        ]);
        $this->mock(KlassciProxyService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('requestWithUserToken')
                ->with(self::TOKEN, 'me/dashboard', 'GET')
                ->andReturn(['data' => [
                    'classe' => ['id' => 700],
                    'cours' => [['id' => 2, 'nom' => 'Algorithme', 'code' => 'ID456789']],
                ]]);
            $mock->shouldReceive('getEmploiTemps')->andReturn(['data' => [self::chargeKlassci(900_301)]]);
        });

        $seances = app(StudentClassesSeancesFetcher::class)->fetch($apprenant, self::TOKEN, '2026-08-01', '2026-08-31');

        $this->assertSame([900_301 => false], $seances->pluck('facultative', 'id')->all());
    }

    public function test_la_liste_a_venir_ne_rend_jamais_une_seance_facultative(): void
    {
        $ligne = (new UpcomingSeanceMapper)->map(collect([self::chargeKlassci(900_401)]), ['id' => 2, 'nom' => 'Algorithme'])->first();

        $this->assertIsArray($ligne);
        $this->assertFalse($ligne['facultative'] ?? null);
    }

    private function enseignant(): User
    {
        return User::factory()->teacher()->for($this->ecole)->create(['last_klassci_sync' => now()]);
    }

    /** @param  array<string, mixed>  $attributs */
    private function miroir(int $klassciId, array $attributs = []): Seance
    {
        return Seance::factory()->for($this->ecole)->create($attributs + [
            'klassci_seance_id' => $klassciId,
            'klassci_classe_id' => 700,
            'is_active' => true,
        ]);
    }

    /**
     * Une charge KLASSCI qui porterait un drapeau `facultative` : il n'est jamais repris.
     *
     * @return array<string, mixed>
     */
    private static function chargeKlassci(int $id): array
    {
        return [
            'id' => $id,
            'matiere' => ['id' => 2],
            'classe' => ['id' => 700, 'nom' => 'B2 COM'],
            'facultative' => true,
            'programmation' => [
                'date' => '2026-08-15',
                'heure_debut' => '2026-08-15T09:00:00.000000Z',
                'heure_fin' => '2026-08-15T10:00:00.000000Z',
            ],
        ];
    }
}
