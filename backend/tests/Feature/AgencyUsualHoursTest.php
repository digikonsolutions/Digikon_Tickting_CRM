<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\AgencyUsualHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** An agency's own finished tickets set its usual hours per work type, by plain rules; the general table is the fallback. */
class AgencyUsualHoursTest extends TestCase
{
    use RefreshDatabase;

    private int $number = 0;

    public function test_the_middle_value_of_finished_tickets_is_used_once_there_are_enough_of_them(): void
    {
        [$agency, $owner, $project] = $this->agencyWithProject('Northwind');
        // Five finished workflow tickets: 1, 2, 3, 3 and 9 hours logged. The middle is 3 h, and the 9 h one does not drag it up.
        foreach ([60, 120, 180, 180, 540] as $minutes) {
            $this->finished($project, 'workflow_build', $minutes);
        }
        // Four of another type are not enough.
        foreach ([30, 30, 30, 30] as $minutes) {
            $this->finished($project, 'form_survey', $minutes);
        }

        $usual = app(AgencyUsualHours::class)->forAgency($agency->id);

        $this->assertSame(['workflow_build' => ['hours' => 3.0, 'tickets' => 5]], $usual);
        $this->assertSame(['hours' => 3.0, 'tickets' => 5, 'source' => 'agency'], app(AgencyUsualHours::class)->forType($agency->id, 'workflow_build'));
        $this->assertSame(['hours' => 2.0, 'tickets' => null, 'source' => 'general'], app(AgencyUsualHours::class)->forType($agency->id, 'form_survey'));
        $this->assertSame(3.0, app(AgencyUsualHours::class)->merged($agency->id)['workflow_build']);
        $this->assertSame(2, app(AgencyUsualHours::class)->merged($agency->id)['form_survey']);
        $this->assertNull(app(AgencyUsualHours::class)->forType($agency->id, null));
        $this->assertNotNull($owner);
    }

    public function test_unfinished_tickets_and_tickets_without_logged_time_do_not_count_and_another_agency_is_never_read(): void
    {
        [$agency, , $project] = $this->agencyWithProject('Northwind');
        [$other, , $theirProject] = $this->agencyWithProject('Contoso');
        foreach (range(1, 5) as $n) {
            $this->finished($theirProject, 'workflow_build', 600);
            $this->finished($project, 'workflow_build', 60, status: 'in_progress');
            $this->finished($project, 'workflow_build', 0);
        }

        $this->assertSame([], app(AgencyUsualHours::class)->forAgency($agency->id));
        $this->assertSame(10.0, app(AgencyUsualHours::class)->forAgency($other->id)['workflow_build']['hours']);
    }

    public function test_the_suggestion_answer_says_how_long_work_like_this_usually_takes_here(): void
    {
        [$agency, $owner, $project] = $this->agencyWithProject('Northwind');
        foreach (range(1, 5) as $n) {
            $this->finished($project, 'workflow_build', 90);
        }

        $own = $this->actingAs($owner)->postJson('/api/agency/ticket-suggestions', ['title' => 'New follow-up workflow'])->assertOk();
        $own->assertJsonPath('work_type.key', 'workflow_build')->assertJsonPath('usual_hours.source', 'agency')->assertJsonPath('usual_hours.hours', 1.5)->assertJsonPath('usual_hours.tickets', 5);

        $none = $this->actingAs($owner)->postJson('/api/agency/ticket-suggestions', ['title' => 'Update our booking form'])->assertOk();
        $none->assertJsonPath('usual_hours.source', 'general');
        $this->assertNotNull($agency);
    }

    /** @return array{0: Agency, 1: User, 2: WorkItem} */
    private function agencyWithProject(string $name): array
    {
        $agency = Agency::create(['name' => $name]);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $owner->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);
        $project = WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $owner->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => 'Site', 'description' => 'Work.', 'estimated_hours' => 20, 'start_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'in_progress',
        ]);

        return [$agency, $owner, $project];
    }

    private function finished(WorkItem $project, string $workType, int $minutes, string $status = 'done'): Ticket
    {
        $this->number++;
        $ticket = Ticket::create([
            'agency_id' => $project->agency_id, 'work_item_id' => $project->id, 'created_by' => $project->client_id, 'number' => $this->number,
            'title' => 'Ticket '.$this->number, 'description' => 'Do it.', 'estimated_hours' => 1, 'position' => $this->number, 'status' => $status,
        ]);
        DB::table('ticket_details')->insert(['ticket_id' => $ticket->id, 'work_type' => $workType, 'created_at' => now(), 'updated_at' => now()]);
        if ($minutes > 0) {
            DB::table('time_entries')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $project->id, 'user_id' => $project->employee_id, 'entry_date' => now()->toDateString(), 'minutes' => $minutes, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $ticket;
    }
}
