<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\LeaveRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** "Who should do this?": rules rank the agency's open projects for a ticket that is being written. Nothing is created. */
class TicketSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private WorkItem $dentist;

    private WorkItem $gym;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday morning, so today can still hold work and the seven days hold six working days.
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00', config('app.timezone')));
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id]);
        $this->dentist = $this->project($this->agency, 'Dentist booking site', 'Alice Able');
        $this->gym = $this->project($this->agency, 'Gym newsletter', 'Bob Baker');
    }

    public function test_the_project_whose_words_and_skills_match_comes_first_with_its_reasons(): void
    {
        $this->dentist->employee->skills()->create(['name' => 'Calendar', 'level' => 'expert']);

        $response = $this->suggest(['title' => 'Dentist booking calendar is broken', 'description' => 'Patients cannot pick a time.']);

        $response->assertOk()
            ->assertJsonPath('suggestions.0.project.id', $this->dentist->id)
            ->assertJsonPath('suggestions.0.employee.name', 'Alice Able')
            ->assertJsonPath('suggestions.0.can_create', true)
            ->assertJsonPath('suggestions.1.project.id', $this->gym->id)
            ->assertJsonPath('clear', true)
            ->assertJsonPath('message', null)
            ->assertJsonPath('priority', 'high')
            ->assertJsonPath('work_type.key', 'calendar_setup');
        $reasons = implode(' | ', $response->json('suggestions.0.reasons'));
        $this->assertStringContainsString('The project mentions: dentist, booking.', $reasons);
        $this->assertStringContainsString('Matching skills: Calendar (expert).', $reasons);
        $this->assertStringContainsString('36 h not yet booked in the next 7 days.', $reasons);
        $this->assertNotEmpty($response->json('work_type.checklist'));
    }

    public function test_a_project_that_asks_for_the_chosen_service_wins_and_a_chosen_work_type_is_kept(): void
    {
        $this->gym->services()->create(['service_key' => 'workflow', 'position' => 0]);

        $this->suggest(['title' => 'Something small', 'service_type' => 'workflow', 'work_type' => 'training_handover'])
            ->assertOk()
            ->assertJsonPath('suggestions.0.project.id', $this->gym->id)
            ->assertJsonPath('clear', true)
            ->assertJsonPath('work_type.key', 'training_handover')
            ->assertJsonPath('priority', 'normal');
    }

    public function test_it_says_when_there_is_no_clear_choice(): void
    {
        $response = $this->suggest(['title' => 'Quarterly stocktake']);

        $response->assertOk()->assertJsonPath('clear', false)->assertJsonPath('work_type', null);
        $this->assertStringContainsString('no single clear choice', $response->json('message'));
    }

    public function test_words_are_matched_whole(): void
    {
        $this->dentist->employee->skills()->create(['name' => 'Form', 'level' => 'expert']);

        $response = $this->suggest(['title' => 'Review the platform']);

        $this->assertStringNotContainsString('Matching skills', json_encode($response->json('suggestions')));
        $response->assertJsonPath('work_type', null);
    }

    public function test_a_long_skill_name_matches_on_its_telling_words(): void
    {
        $this->gym->employee->skills()->create(['name' => 'GHL Workflow Automation', 'level' => 'intermediate']);
        $this->gym->employee->skills()->create(['name' => 'Booking Calendars', 'level' => 'intermediate']);
        $this->gym->employee->skills()->create(['name' => 'CRM Configuration', 'level' => 'intermediate']);

        $reasons = implode(' | ', $this->suggest(['title' => 'One calendar and a workflow configuration'])->json('suggestions.0.reasons'));

        $this->assertStringContainsString('Matching skills: Booking Calendars (intermediate), GHL Workflow Automation (intermediate).', $reasons);
        $this->assertStringNotContainsString('CRM', $reasons);
    }

    public function test_leave_lowers_the_rank_and_shows_only_the_dates(): void
    {
        LeaveRequest::create([
            'user_id' => $this->dentist->employee_id, 'type' => 'sick', 'start_date' => '2026-11-30', 'end_date' => '2026-12-04',
            'days' => 5, 'reason' => 'A private medical reason', 'status' => 'approved',
        ]);

        $response = $this->suggest(['title' => 'Dentist reminder']);

        $response->assertOk()->assertJsonPath('suggestions.0.project.id', $this->gym->id)->assertJsonPath('suggestions.1.warnings.0', 'Away until 4 Dec.');
        // Five of the six working days are leave, so only Saturday is free.
        $this->assertContains('6 h not yet booked in the next 7 days.', $response->json('suggestions.1.reasons'));
        $this->assertStringNotContainsStringIgnoringCase('sick', $response->getContent());
        $this->assertStringNotContainsString('private medical', $response->getContent());
    }

    public function test_leave_that_is_not_approved_is_ignored(): void
    {
        LeaveRequest::create([
            'user_id' => $this->dentist->employee_id, 'type' => 'annual', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02',
            'days' => 2, 'reason' => 'Trip', 'status' => 'pending',
        ]);

        $this->suggest(['title' => 'Dentist reminder'])->assertOk()->assertJsonPath('suggestions.0.warnings', []);
    }

    public function test_a_project_without_room_cannot_be_chosen_and_comes_last(): void
    {
        $this->ticket($this->dentist, 9);

        $response = $this->suggest(['title' => 'Dentist booking form', 'estimated_hours' => 2]);

        $response->assertOk()
            ->assertJsonPath('suggestions.0.project.id', $this->gym->id)
            ->assertJsonPath('suggestions.1.project.id', $this->dentist->id)
            ->assertJsonPath('suggestions.1.can_create', false);
        $this->assertContains('Only 1 h left on this project.', $response->json('suggestions.1.warnings'));
        $this->assertContains('1 open ticket on your projects.', $response->json('suggestions.1.reasons'));

        $full = $this->suggest(['title' => 'Dentist booking form', 'estimated_hours' => 50]);
        $full->assertJsonPath('clear', false);
        $this->assertStringContainsString('No open project has enough hours left', $full->json('message'));
    }

    public function test_a_better_match_without_room_is_named_and_always_shown(): void
    {
        config(['ticket_suggestions.limit' => 1]);
        $this->gym->employee->skills()->create(['name' => 'Reminder', 'level' => 'beginner']);
        $this->ticket($this->dentist, 10);

        $response = $this->suggest(['title' => 'Dentist booking site reminder', 'estimated_hours' => 1]);

        $response->assertOk()->assertJsonPath('clear', false)->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.project.id', $this->dentist->id)->assertJsonPath('suggestions.0.can_create', false);
        $this->assertStringContainsString('The closest match, Dentist booking site, does not have enough hours left.', $response->json('message'));
    }

    public function test_another_agency_is_never_read_or_named(): void
    {
        $other = Agency::create(['name' => 'Contoso']);
        $theirs = $this->project($other, 'Dentist booking calendar', 'Zed Zulu');

        $response = $this->suggest(['title' => 'Dentist booking calendar']);

        $response->assertOk()->assertJsonCount(2, 'suggestions');
        $this->assertNotContains($theirs->id, array_column(array_column($response->json('suggestions'), 'project'), 'id'));
        $this->assertStringNotContainsString('Zed Zulu', $response->getContent());
        $this->assertStringNotContainsString('Contoso', $response->getContent());
    }

    public function test_closed_projects_ended_assignments_and_inactive_employees_are_left_out(): void
    {
        $done = $this->project($this->agency, 'Finished work', 'Cat Cole');
        $done->forceFill(['status' => 'completed'])->save();
        $ended = $this->project($this->agency, 'Ended work', 'Dan Dent');
        $ended->assignment->forceFill(['status' => 'ended', 'active_employee_id' => null])->save();
        $this->gym->employee->forceFill(['is_active' => false])->save();

        $this->suggest(['title' => 'Anything'])->assertOk()->assertJsonCount(1, 'suggestions')->assertJsonPath('suggestions.0.project.id', $this->dentist->id);
    }

    public function test_it_says_when_there_is_no_open_project(): void
    {
        WorkItem::query()->update(['status' => 'cancelled']);

        $response = $this->suggest(['title' => 'Anything']);

        $response->assertOk()->assertJsonCount(0, 'suggestions')->assertJsonPath('clear', false);
        $this->assertStringContainsString('no open project', $response->json('message'));
    }

    public function test_it_creates_and_changes_nothing(): void
    {
        $this->suggest(['title' => 'Dentist booking form'])->assertOk();

        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(0, (int) $this->agency->fresh()->ticket_sequence);
    }

    public function test_only_active_agency_owners_and_clients_may_ask(): void
    {
        $this->postJson('/api/agency/ticket-suggestions', ['title' => 'x'])->assertUnauthorized();
        foreach ([Role::Employee, Role::Admin] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/api/agency/ticket-suggestions', ['title' => 'x'])->assertForbidden();
        }
        $this->actingAs($this->client)->postJson('/api/agency/ticket-suggestions', ['title' => 'x'])->assertOk();

        $this->agency->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($this->owner->fresh())->postJson('/api/agency/ticket-suggestions', ['title' => 'x'])->assertForbidden();
    }

    public function test_the_request_is_validated(): void
    {
        $this->suggest(['service_type' => 'nope', 'work_type' => 'nope', 'estimated_hours' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'service_type', 'work_type', 'estimated_hours']);
    }

    private function suggest(array $payload): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/agency/ticket-suggestions', $payload);
    }

    private function project(Agency $agency, string $title, string $employeeName): WorkItem
    {
        $employee = User::factory()->create(['role' => Role::Employee, 'name' => $employeeName]);
        $assignment = EmployeeAssignment::create([
            'holder_id' => $this->owner->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id,
            'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now(),
        ]);

        return WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $this->client->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => $title, 'description' => 'Ongoing work.', 'estimated_hours' => 10,
            'start_date' => '2026-11-30', 'due_date' => '2026-12-11', 'status' => 'scheduled',
        ]);
    }

    private function ticket(WorkItem $project, float $hours): Ticket
    {
        return Ticket::create([
            'agency_id' => $project->agency_id, 'work_item_id' => $project->id, 'created_by' => $this->owner->id, 'number' => 1,
            'title' => 'Earlier ticket', 'description' => 'Earlier.', 'estimated_hours' => $hours, 'position' => 1, 'status' => 'todo',
        ]);
    }
}
