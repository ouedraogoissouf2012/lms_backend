<?php

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * lms_backend#1941, point 3 : les réponses du responsable CHOISI suivent `docs/openapi.yaml`.
 * Liste des éligibles (200, 403 KLASSCI), et refus d'un non éligible (422
 * `responsable_non_eligible`) en création et en modification. Jeton Bearer réel.
 */
final class ResponsableDeSeanceContractTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const ELIGIBLES = '/lms/seances/responsables-eligibles';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        Queue::fake();
        Carbon::setTestNow('2027-01-04 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_200_les_eligibles_et_le_responsable_propose(): void
    {
        [$admin, $requete] = $this->couple();

        $reponse = $this->asTenant($admin)->getJson('/api'.self::ELIGIBLES.$requete)->assertOk();

        $this->assertMatchesOpenApiResponse($reponse, self::ELIGIBLES, 'get');
        $reponse->assertJsonCount(1, 'data');
        $this->assertOpenApiSchemaRefuseSans($reponse, self::ELIGIBLES, 'get', 'meta');
    }

    public function test_403_une_ecole_klassci(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);

        $reponse = $this->asTenant($this->membre($klassci, 'superAdmin'))->getJson('/api'.self::ELIGIBLES)->assertForbidden();

        $this->assertMatchesOpenApiResponse($reponse, self::ELIGIBLES, 'get');
    }

    public function test_422_un_non_eligible_a_la_creation_et_a_la_modification(): void
    {
        [$admin, , $classe, $matiere] = $this->couple();
        $autre = $this->membre(Institution::query()->findOrFail($admin->institution_id), 'enseignant');
        $charge = [
            'titre' => 'TP de physique', 'date_seance' => '2027-01-05T09:00:00+00:00', 'classe_id' => $classe, 'matiere_id' => $matiere,
        ];

        $creation = $this->asTenant($admin)->postJson('/api/lms/seances', $charge + ['responsable_id' => $autre->id])
            ->assertUnprocessable();
        $this->assertMatchesOpenApiResponse($creation, '/lms/seances', 'post');

        $seance = Seance::query()->withoutGlobalScopes()->findOrFail(
            $this->asTenant($admin)->postJson('/api/lms/seances', $charge)->assertCreated()->json('data.id'),
        );
        $modification = $this->asTenant($admin)->putJson("/api/lms/seances/{$seance->id}", ['responsable_id' => $autre->id])
            ->assertUnprocessable();
        $this->assertMatchesOpenApiResponse($modification, '/lms/seances/{seanceId}', 'put');
    }

    /** @return array{User, string, int, int} l'admin, la requête du couple, la classe, la matière */
    private function couple(): array
    {
        $ecole = $this->ecole();
        $classe = $this->classe($ecole, '6e A');
        $matiere = $this->matiere($ecole, 'Maths');
        $this->programme($classe, $matiere, $this->membre($ecole, 'enseignant'));

        return [
            $this->membre($ecole, 'superAdmin'),
            '?classe_id='.$classe->id.'&matiere_id='.$matiere->id,
            (int) $classe->id,
            (int) $matiere->id,
        ];
    }
}
