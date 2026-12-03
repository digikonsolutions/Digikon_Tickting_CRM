<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Giving a ticket to another employee = moving it to that employee's project (see TicketMover). */
class TicketAssignTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private User $otherClient;

    private WorkItem $mine;

    private WorkItem $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id]);
        $this->otherClient = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id]);
        $this->mine = $this->project($this->agency, 'Alice project', 4);
        $this->theirs = $this->project($this->agency, 'Bob project', 4);
    }

    public function test_a_client_can_move_their_own_ticket_to_another_employees_project(): void
    {
        $ticket = $this->ticket($this->mine, $this->client, 2);

        $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->theirs->id])
            ->assertOk()
            ->assertJsonPath('ticket.id', $ticket->id);

        $ticket->refresh();
        $this->assertSame($this->theirs->id, $ticket->work_item_id);
        $this->assertNotNull($ticket->start_date);
        $this->assertSame(2.0, (float) $ticket->allocations()->sum('hours'));
        $this->assertTrue(TicketEvent::query()->where('ticket_id', $ticket->id)->where('type', 'assigned')->exists());
    }

    public function test_the_hours_leave_the_old_project_and_are_taken_in_the_new_one(): void
    {
        $stay = $this->ticket($this->mine, $this->client, 1);
        $go = $this->ticket($this->mine, $this->client, 3);
        $this->assertSame(4.0, (float) $stay->allocations()->sum('hours') + (float) $go->allocations()->sum('hours'));

        $this->actingAs($this->owner)->postJson("/api/agency/tickets/{$go->id}/assign", ['work_item_id' => $this->theirs->id])->assertOk();

        $this->assertSame(1.0, (float) $stay->fresh()->allocations()->sum('hours'));
        $this->assertSame(3.0, (float) $go->fresh()->allocations()->sum('hours'));
    }

    public function test_an_owner_can_move_a_ticket_someone_else_created_but_a_client_cannot(): void
    {
        $ticket = $this->ticket($this->mine, $this->client, 1);

        $this->actingAs($this->otherClient)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->theirs->id])->assertForbidden();
        $this->assertSame($this->mine->id, $ticket->fresh()->work_item_id);

        $this->actingAs($this->owner)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->theirs->id])->assertOk();
    }

    public function test_a_move_that_does_not_fit_the_target_projects_hours_changes_nothing(): void
    {
        $this->ticket($this->theirs, $this->client, 3);
        $ticket = $this->ticket($this->mine, $this->client, 2);

        $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->theirs->id])
            ->assertUnprocessable()->assertJsonValidationErrors('estimated_hours');

        $ticket->refresh();
        $this->assertSame($this->mine->id, $ticket->work_item_id);
        $this->assertSame(2.0, (float) $ticket->allocations()->sum('hours'));
    }

    public function test_only_tickets_that_have_not_started_can_move(): void
    {
        foreach (['in_progress', 'in_review', 'done', 'cancelled'] as $status) {
            $ticket = $this->ticket($this->mine, $this->client, 1, $status);
            $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->theirs->id])->assertUnprocessable();
            $this->assertSame($this->mine->id, $ticket->fresh()->work_item_id);
        }
    }

    public function test_another_agencys_project_looks_like_a_missing_one(): void
    {
        $ticket = $this->ticket($this->mine, $this->client, 1);
        $other = Agency::create(['name' => 'Other']);
        $foreign = $this->project($other, 'Foreign', 4);

        $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $foreign->id])->assertNotFound();
        $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => 999999])->assertNotFound();
        $this->assertSame($this->mine->id, $ticket->fresh()->work_item_id);
    }

    public function test_another_agencys_users_and_other_roles_cannot_use_it(): void
    {
        $ticket = $this->ticket($this->mine, $this->client, 1);
        $outsider = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => Agency::create(['name' => 'Other'])->id]);
        $body = ['work_item_id' => $this->theirs->id];

        $this->actingAs($outsider)->postJson("/api/agency/tickets/{$ticket->id}/assign", $body)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => Role::Employee]))->postJson("/api/agency/tickets/{$ticket->id}/assign", $body)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->postJson("/api/agency/tickets/{$ticket->id}/assign", $body)->assertForbidden();
    }

    public function test_it_requires_authentication(): void
    {
        $this->postJson('/api/agency/tickets/1/assign', ['work_item_id' => 1])->assertUnauthorized();
    }

    public function test_it_refuses_the_same_project_a_missing_target_and_a_suspended_agency(): void
    {
        $ticket = $this->ticket($this->mine, $this->client, 1);

        $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->mine->id])->assertUnprocessable();
        $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", [])->assertUnprocessable();

        $this->agency->update(['status' => 'suspended']);
        $this->actingAs(User::query()->findOrFail($this->client->id))->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->theirs->id])->assertForbidden();
    }

    public function test_the_route_is_throttled(): void
    {
        RateLimiter::clear('work-order');
        $ticket = $this->ticket($this->mine, $this->client, 1);
        $status = 200;
        for ($i = 0; $i < 80 && $status !== 429; $i++) {
            $status = $this->actingAs($this->client)->postJson("/api/agency/tickets/{$ticket->id}/assign", ['work_item_id' => $this->mine->id])->status();
        }
        $this->assertSame(429, $status);
    }

    private function project(Agency $agency, string $title, float $hours): WorkItem
    {
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create([
            'holder_id' => $this->client->id,
            'agency_id' => $agency->id,
            'employee_id' => $employee->id,
            'status' => 'active',
            'active_employee_id' => $employee->id,
            'started_at' => now(),
        ]);
        $monday = CarbonImmutable::now(config('app.timezone'))->startOfWeek()->addWeek();
        $item = WorkItem::create([
            'agency_id' => $agency->id,
            'client_id' => $this->client->id,
            'assignment_id' => $assignment->id,
            'employee_id' => $employee->id,
            'title' => $title,
            'description' => 'Description.',
            'estimated_hours' => $hours,
            'start_date' => $monday->toDateString(),
            'due_date' => $monday->addDays(4)->toDateString(),
            'status' => 'scheduled',
        ]);
        foreach ([0, 1] as $day) {
            $item->allocations()->create(['employee_id' => $employee->id, 'work_date' => $monday->addDays($day)->toDateString(), 'hours' => number_format($hours / 2, 2, '.', '')]);
        }

        return $item;
    }

    private function ticket(WorkItem $project, User $creator, float $hours, string $status = 'todo'): Ticket
    {
        $ticket = Ticket::create([
            'agency_id' => $project->agency_id,
            'work_item_id' => $project->id,
            'created_by' => $creator->id,
            'number' => Ticket::query()->count() + 1,
            'title' => 'Ticket '.($project->tickets()->count() + 1),
            'description' => 'Ticket description.',
            'estimated_hours' => $hours,
            'position' => $project->tickets()->count() + 1,
            'status' => $status,
        ]);
        if (! in_array($status, ['done', 'cancelled'], true)) {
            app(\App\Services\TicketPlanner::class)->plan($project);
        }

        return $ticket->fresh();
    }
}
