<?php

namespace Tests\Feature\Requests;

use App\Exceptions\MissingKlassciTokenException;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

class ActivateVisioRequestTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private Institution $institution;

    private User $student;

    private User $teacher;

    private User $coordinator;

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
            ->create(['klassci_token' => 'token-'.uniqid()]);
        $this->coordinator = User::factory()
            ->coordinator()
            ->for($this->institution)
            ->create(['klassci_token' => 'token-'.uniqid()]);
        $this->seance = Seance::factory()
            ->forInstitution($this->institution)
            ->forTeacher($this->teacher->klassci_enseignant_id)
            ->create();
    }

    public function test_unauthenticated_cannot_activate(): void
    {
        $response = $this->postJson("/api/lms/seances/{$this->seance->id}/activate-visio");

        $response->assertStatus(401);
    }

    public function test_student_cannot_activate(): void
    {
        Sanctum::actingAs($this->student);
        $response = $this->postJson("/api/lms/seances/{$this->seance->id}/activate-visio");

        $response->assertStatus(403);
    }

    /**
     * Le jeton est une condition du TRAVAIL (l'emploi du temps KLASSCI), pas un
     * droit : son absence est le 401 motivé de #806, rendu par le service — et
     * non plus un 403 générique de la FormRequest. Vrai jeton porteur (`asTenant`).
     */
    public function test_teacher_without_klassci_token_gets_the_motivated_401(): void
    {
        $teacherWithoutToken = User::factory()
            ->teacher()
            ->for($this->institution)
            ->create(['klassci_token' => null]);

        $this->asTenant($teacherWithoutToken)
            ->postJson("/api/lms/seances/{$this->seance->id}/activate-visio")
            ->assertUnauthorized()
            ->assertExactJson(MissingKlassciTokenException::payload());
    }

    public function test_teacher_with_token_can_attempt_activation(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->postJson("/api/lms/seances/{$this->seance->id}/activate-visio");

        $this->assertNotEquals(401, $response->status());
        $this->assertNotEquals(403, $response->status());
    }

    public function test_coordinator_with_token_can_attempt_activation(): void
    {
        Sanctum::actingAs($this->coordinator);
        $response = $this->postJson("/api/lms/seances/{$this->seance->id}/activate-visio");

        $this->assertNotEquals(401, $response->status());
        $this->assertNotEquals(403, $response->status());
    }

    public function test_coordinator_without_token_gets_the_motivated_401(): void
    {
        $coordWithoutToken = User::factory()
            ->coordinator()
            ->for($this->institution)
            ->create(['klassci_token' => null]);

        $this->asTenant($coordWithoutToken)
            ->postJson("/api/lms/seances/{$this->seance->id}/activate-visio")
            ->assertUnauthorized()
            ->assertExactJson(MissingKlassciTokenException::payload());
    }

    public function test_authorized_user_passes_formrequest_validation(): void
    {
        Sanctum::actingAs($this->teacher);
        $response = $this->postJson("/api/lms/seances/{$this->seance->klassci_seance_id}/activate-visio");

        $this->assertNotEquals(401, $response->status());
        $this->assertNotEquals(403, $response->status());
    }
}
