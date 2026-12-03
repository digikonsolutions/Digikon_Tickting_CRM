<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agency clients can edit projects of their agency (and add tickets), the same as owners. */
class ClientProjectEditTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $agency = Agency::create(['name' => 'Northwind']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id]);
        $client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $agency->id]);
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $owner->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);
        $monday = CarbonImmutable::now(config('app.timezone'))->startOfWeek()->addWeek();
        $project = WorkItem::create(['agency_id' => $agency->id, 'client_id' => $owner->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id, 'title' => 'Original', 'description' => 'Text.', 'estimated_hours' => 4, 'start_date' => $monday->toDateString(), 'due_date' => $monday->addDays(4)->toDateString(), 'status' => 'scheduled']);
        $project->allocations()->create(['employee_id' => $employee->id, 'work_date' => $monday->toDateString(), 'hours' => '4.00']);

        return [$agency, $owner, $client, $employee, $project];
    }

    public function test_a_client_can_edit_a_project_of_their_agency_that_an_owner_created(): void
    {
        [, , $client, , $project] = $this->fixture();

        $this->actingAs($client)->patchJson("/api/agency/projects/{$project->id}", ['title' => 'Renamed by client', 'description' => 'New text.'])->assertOk();

        $this->assertSame('Renamed by client', $project->fresh()->title);
    }

    public function test_a_client_can_add_a_ticket_and_an_owner_can_too(): void
    {
        [, $owner, $client, , $project] = $this->fixture();
        $body = ['title' => 'New ticket', 'description' => 'Do it.', 'estimated_hours' => 1];

        $this->actingAs($client)->postJson("/api/agency/projects/{$project->id}/tickets", $body)->assertCreated();
        $this->actingAs($owner)->postJson("/api/agency/projects/{$project->id}/tickets", $body)->assertCreated();
    }

    public function test_other_agencies_and_other_roles_still_cannot_edit(): void
    {
        [, , , $employee, $project] = $this->fixture();
        $outsider = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => Agency::create(['name' => 'Other'])->id]);

        $this->actingAs($outsider)->patchJson("/api/agency/projects/{$project->id}", ['title' => 'Hijack'])->assertNotFound();
        $this->actingAs($employee)->patchJson("/api/agency/projects/{$project->id}", ['title' => 'Hijack'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->patchJson("/api/agency/projects/{$project->id}", ['title' => 'Hijack'])->assertForbidden();
        $this->assertSame('Original', $project->fresh()->title);
    }
}
