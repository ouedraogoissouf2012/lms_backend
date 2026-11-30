<?php

namespace Tests\Feature\Requests;

use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * #1566 : l'école est en mode KLASSCI (la factory par défaut). `deactivate-visio` y désigne
 * la séance par son `klassci_seance_id`, celui qu'envoie « Mes séances »
 * (`useTeacherSeances.js:181`) ; son id local n'y désigne plus rien.
 */
class DeactivateVisioRequestTest extends TestCase
{
    use RefreshDatabase;

    private Institution $institution;

    private User $student;

    private User $teacher;

    private User $otherTeacher;

    private Seance $seance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();

        $this->institution = Institution::factory()->create();
        $this->student = User::factory()->student()->for($this->institution)->create();
        $this->teacher = User::factory()
            ->teacher()
            ->for($this->institution)
            ->create(['klassci_id' => 100]);
        $this->otherTeacher = User::factory()
            ->teacher()
            ->for($this->institution)
            ->create(['klassci_id' => 101]);
        $this->seance = Seance::factory()
            ->forInstitution($this->institution)
            ->forTeacher($this->teacher->klassci_enseignant_id)
            ->withVisio()
            ->create();
    }

    public function test_unauthenticated_cannot_deactivate(): void
    {
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/deactivate-visio");

        $response->assertStatus(401);
    }

    public function test_student_cannot_deactivate(): void
    {
        Sanctum::actingAs($this->student);
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/deactivate-visio");

        $response->assertStatus(403);
    }

    public function test_teacher_can_deactivate_own_seance(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/deactivate-visio");

        $this->assertNotEquals(401, $response->status());
        $this->assertNotEquals(403, $response->status());
    }

    public function test_teacher_cannot_deactivate_other_teacher_seance(): void
    {
        Sanctum::actingAs($this->otherTeacher);
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/deactivate-visio");

        $response->assertStatus(403);
    }

    /** La règle de gestion de la visio : le personnel de gestion désactive, comme il active. */
    public function test_coordinator_can_deactivate(): void
    {
        $coordinator = User::factory()
            ->coordinator()
            ->for($this->institution)
            ->create();

        Sanctum::actingAs($coordinator);
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/deactivate-visio");

        $response->assertOk();
    }

    public function test_nonexistent_seance_returns_404(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->postJson('/api/lms/seances/99999/deactivate-visio');

        $response->assertNotFound();
    }

    public function test_deactivate_by_klassci_seance_id(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/deactivate-visio");

        $response->assertStatus(200);
    }

    public function test_other_teacher_cannot_deactivate_local_seance_without_klassci_owner(): void
    {
        $seance = Seance::factory()
            ->forInstitution($this->institution)
            ->create([
                'klassci_enseignant_id' => null,
                'created_by' => $this->teacher->id,
                'visio_enabled' => true,
            ]);

        $this->withToken($this->otherTeacher->createToken('698')->plainTextToken)
            ->postJson("/api/lms/seances/{$seance->klassci_seance_id}/deactivate-visio")
            ->assertStatus(403);
    }

    public function test_teacher_without_ownership_returns_403(): void
    {
        $seanceWithoutOwner = Seance::factory()
            ->forInstitution($this->institution)
            ->create(['klassci_enseignant_id' => 999]);

        Sanctum::actingAs($this->teacher);
        $response = $this->postJson("/api/lms/seances/{$seanceWithoutOwner->klassci_seance_id}/deactivate-visio");

        $response->assertStatus(403);
    }
}
