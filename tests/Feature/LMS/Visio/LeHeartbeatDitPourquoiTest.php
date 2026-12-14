<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Enums\InstitutionMode;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1903 (jumelle serveur de frontend_lms#816) — le 404 du heartbeat dit POURQUOI la participation a cessé.
 *
 * Avant, « Aucune participation active trouvée » sans motif couvrait trois situations : un élève coupé pour
 * inactivité alors que la visio est en cours (#1886), une visio terminée, une sortie par un autre chemin. Le front
 * ne pouvait pas les distinguer et fermait la salle dans les trois cas, en silence. Désormais :
 * - `visio_ended` : la visio de la séance n'est plus en cours (le front ferme la salle, avec ce motif) ;
 * - `participation_closed` : la visio est en cours, la participation est fermée (le front rejoint une fois).
 *
 * Les deux volets (école autonome : id local ; école KLASSCI : id KLASSCI), deux écoles séparées. Vrai jeton.
 */
final class LeHeartbeatDitPourquoiTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/lms/seances/{seanceId}/heartbeat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
    }

    /** @return iterable<string, array{InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école autonome' => [InstitutionMode::Standalone];
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
    }

    #[DataProvider('volets')]
    public function test_coupe_pendant_une_visio_en_cours_le_motif_est_participation_closed(InstitutionMode $mode): void
    {
        [$eleve, $seance] = $this->eleveEtSeance($mode, ['visio_status' => 'active', 'visio_active' => true]);
        $this->participation($eleve, $seance, 'disconnected');

        $reponse = $this->battre($eleve, $seance, $mode)->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('reason', 'participation_closed');

        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
        $this->assertOpenApiSchemaRefuseSans($reponse, self::CHEMIN, 'post', 'message');
    }

    #[DataProvider('volets')]
    public function test_jamais_entre_pendant_une_visio_en_cours_le_motif_est_participation_closed(InstitutionMode $mode): void
    {
        [$eleve, $seance] = $this->eleveEtSeance($mode, ['visio_status' => 'active', 'visio_active' => true]);

        $this->battre($eleve, $seance, $mode)->assertNotFound()->assertJsonPath('reason', 'participation_closed');
    }

    #[DataProvider('volets')]
    public function test_visio_terminee_le_motif_est_visio_ended(InstitutionMode $mode): void
    {
        [$eleve, $seance] = $this->eleveEtSeance($mode, [
            'visio_status' => 'terminee', 'visio_active' => false, 'visio_ended_at' => now()->subMinute(),
        ]);
        $this->participation($eleve, $seance, 'disconnected');

        $reponse = $this->battre($eleve, $seance, $mode)->assertNotFound()->assertJsonPath('reason', 'visio_ended');

        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
    }

    /** Une visio programmée n'est pas « terminée » : le motif est celui de son état, comme au 400 de `join`. */
    public function test_visio_programmee_le_motif_est_visio_not_started(): void
    {
        [$eleve, $seance] = $this->eleveEtSeance(InstitutionMode::Standalone, ['visio_status' => 'programmee', 'visio_active' => false, 'visio_started_at' => null]);

        $this->battre($eleve, $seance, InstitutionMode::Standalone)->assertNotFound()->assertJsonPath('reason', 'visio_not_started');
    }

    /** Une visio marquée inactive sans statut terminé (fermeture partielle d'avant #1888) n'est plus en cours. */
    public function test_visio_inactive_le_motif_est_visio_ended(): void
    {
        [$eleve, $seance] = $this->eleveEtSeance(InstitutionMode::Standalone, ['visio_status' => 'active', 'visio_active' => false]);
        $this->participation($eleve, $seance, 'disconnected');

        $this->battre($eleve, $seance, InstitutionMode::Standalone)->assertNotFound()->assertJsonPath('reason', 'visio_ended');
    }

    /** Témoin : une participation connectée bat toujours, 200. */
    #[DataProvider('volets')]
    public function test_une_participation_connectee_bat_toujours(InstitutionMode $mode): void
    {
        [$eleve, $seance] = $this->eleveEtSeance($mode, ['visio_status' => 'active', 'visio_active' => true]);
        $this->participation($eleve, $seance, 'connected');

        $reponse = $this->battre($eleve, $seance, $mode)->assertOk()->assertJsonPath('success', true);

        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
        $this->assertOpenApiSchemaRefuseSans($reponse, self::CHEMIN, 'post', 'data');
    }

    /** Témoin : une séance inconnue reste un 404 sans motif de participation. */
    public function test_une_seance_inconnue_reste_404_sans_motif(): void
    {
        $eleve = $this->membre($this->ecole(), 'etudiant');

        $reponse = $this->asTenant($eleve)->postJson('/api/lms/seances/987654/heartbeat')->assertNotFound();

        self::assertNull($reponse->json('reason'));
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
    }

    /** La séance d'une AUTRE école reste introuvable : aucun motif ne dit rien de sa visio. */
    public function test_la_seance_d_une_autre_ecole_reste_introuvable(): void
    {
        [, $seance] = $this->eleveEtSeance(InstitutionMode::Standalone, ['visio_status' => 'terminee', 'visio_active' => false]);
        $ailleurs = $this->membre($this->ecole(), 'etudiant');

        $reponse = $this->asTenant($ailleurs)->postJson("/api/lms/seances/{$seance->id}/heartbeat")->assertNotFound();

        self::assertNull($reponse->json('reason'));
    }

    /**
     * @param  array<string, mixed>  $visio
     * @return array{0: User, 1: Seance}
     */
    private function eleveEtSeance(InstitutionMode $mode, array $visio): array
    {
        $ecole = $this->ecole($mode);
        $seance = Seance::factory()->forInstitution($ecole)->create([
            'visio_enabled' => true, 'visio_started_at' => now()->subMinutes(30),
        ] + $visio + ($mode === InstitutionMode::Standalone ? ['klassci_seance_id' => null] : []));

        return [$this->membre($ecole, 'etudiant'), $seance];
    }

    private function participation(User $eleve, Seance $seance, string $statut): void
    {
        ESBTPAttendance::factory()->create([
            'institution_id' => $seance->institution_id, 'seance_id' => $seance->id, 'user_id' => $eleve->id,
            'status' => $statut, 'joined_at' => now()->subMinutes(20), 'last_seen_at' => now()->subMinutes(6),
            'left_at' => $statut === 'connected' ? null : now()->subMinutes(6),
        ]);
    }

    /** Le heartbeat de l'élève, sur l'id que son volet donne au front (local, ou KLASSCI). */
    private function battre(User $eleve, Seance $seance, InstitutionMode $mode): TestResponse
    {
        $id = $mode === InstitutionMode::Klassci ? $seance->klassci_seance_id : $seance->id;
        self::assertNotNull($id, 'la séance KLASSCI porte son id KLASSCI');

        return $this->asTenant($eleve)->postJson("/api/lms/seances/{$id}/heartbeat");
    }
}
