<?php

namespace Tests\Feature\Requests;

use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeleteSeanceRequestTest extends TestCase
{
    use RefreshDatabase;

    private Institution $institution;

    private User $teacher;

    private User $otherTeacher;

    private User $coordinator;

    private User $student;

    private Seance $seance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();

        $this->institution = Institution::factory()->create();
        $this->teacher = User::factory()->teacher()->for($this->institution)->create([
            'klassci_id' => 100,
            'klassci_enseignant_id' => 100,
        ]);
        $this->otherTeacher = User::factory()->teacher()->for($this->institution)->create([
            'klassci_id' => 101,
            'klassci_enseignant_id' => 101,
        ]);
        // `klassci_id` EXPLICITE, et ce n'est pas cosmétique. La factory tire
        // `fake()->unique()->numberBetween(1, 10000)` : `unique()` garantit
        // l'unicité entre valeurs qu'il génère, mais il IGNORE les 100 et 101
        // écrits en dur ci-dessus. Deux chances sur 10 000 par exécution de
        // violer l'index unique (klassci_id, institution_id) — tombé en CI le
        // 2026-09-03, sur la seule jambe redis, la séquence déterministe de
        // faker ayant été décalée par des tests ajoutés ailleurs.
        $this->coordinator = User::factory()->coordinator()->for($this->institution)->create([
            'klassci_id' => 102,
        ]);
        $this->student = User::factory()->student()->for($this->institution)->create([
            'klassci_id' => 103,
        ]);
        $this->seance = Seance::factory()
            ->forInstitution($this->institution)
            ->create([
                'klassci_enseignant_id' => 100,
            ]);
    }

    public function test_unauthenticated_cannot_delete(): void
    {
        $response = $this->deleteJson("/api/lms/seances/{$this->seance->klassci_seance_id}");

        $response->assertStatus(401);
    }

    public function test_student_cannot_delete(): void
    {
        Sanctum::actingAs($this->student);
        $response = $this->deleteJson("/api/lms/seances/{$this->seance->klassci_seance_id}");

        $response->assertStatus(403);
    }

    public function test_teacher_can_delete_own_seance(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->deleteJson("/api/lms/seances/{$this->seance->klassci_seance_id}");

        $this->assertTrue(in_array($response->status(), [200, 201, 204]));
    }

    public function test_teacher_cannot_delete_others_seance(): void
    {
        Sanctum::actingAs($this->otherTeacher);
        $response = $this->deleteJson("/api/lms/seances/{$this->seance->klassci_seance_id}");

        $response->assertStatus(403);
    }

    public function test_coordinator_can_delete_any_seance(): void
    {
        Sanctum::actingAs($this->coordinator);
        $response = $this->deleteJson("/api/lms/seances/{$this->seance->klassci_seance_id}");

        $this->assertTrue(in_array($response->status(), [200, 201, 204]));
    }

    public function test_nonexistent_returns_403(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->deleteJson('/api/lms/seances/99999');

        $response->assertStatus(403);
    }

    /**
     * #1154, étape C : dans cette école KLASSCI, l'id LOCAL passe par sa porte. La porte
     * historique ne parle plus que l'espace KLASSCI (ces trois tests l'employaient avec un id
     * local ; `SuppressionStricteEnEcoleKlassciTest` en garde le nouveau sens).
     */
    public function test_teacher_can_delete_by_local_id(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->deleteJson("/api/lms/seances/local/{$this->seance->id}");

        $this->assertTrue(in_array($response->status(), [200, 201, 204]));
    }

    public function test_other_teacher_cannot_delete_local_seance_without_klassci_owner(): void
    {
        $seanceNoOwner = Seance::factory()
            ->forInstitution($this->institution)
            ->create([
                'klassci_enseignant_id' => null,
                'created_by' => $this->teacher->id,
            ]);

        $this->withToken($this->otherTeacher->createToken('698')->plainTextToken)
            ->deleteJson("/api/lms/seances/local/{$seanceNoOwner->id}")
            ->assertStatus(403);
    }

    public function test_creator_can_delete_local_seance(): void
    {
        $seanceNoOwner = Seance::factory()
            ->forInstitution($this->institution)
            ->create([
                'klassci_enseignant_id' => null,
                'created_by' => $this->teacher->id,
            ]);

        $this->withToken($this->teacher->createToken('698')->plainTextToken)
            ->deleteJson("/api/lms/seances/local/{$seanceNoOwner->id}")
            ->assertSuccessful();
    }

    public function test_multiple_teachers_cannot_delete_same_seance(): void
    {
        Sanctum::actingAs($this->otherTeacher);
        $response = $this->deleteJson("/api/lms/seances/{$this->seance->klassci_seance_id}");

        $response->assertStatus(403);

        // Verify seance still exists
        $this->assertNotNull(Seance::find($this->seance->id));
    }
}
