<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TimelineEvent;
use App\Models\User;
use App\Models\WorkItem;
use App\Notifications\TimelineNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Scheduling is the admin's alone: one project total from its days, and separate hours for each ticket. */
class TimelineSchedulingTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private $agency;

    private User $owner;

    private User $employee;

    private User $admin;

    private EmployeeAssignment $assignment;

    private WorkItem $project;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scheduling.admin_only_scheduling' => true, 'scheduling.require_timeline_review' => true]);
        $this->setUpWeek();
        $this->agency = $this->makeAgency('Northwind');
        $this->owner = $this->makeOwner($this->agency, 'Olive Owner');
        $this->employee = $this->makeEmployee('Ed Employee');
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin', 'is_active' => true]);
        $this->assignment = $this->hold($this->employee, $this->agency, $this->owner);
        $id = $this->actingAs($this->owner)->postJson('/api/agency/projects', ['title' => 'Website build', 'description' => 'Build it.', 'estimated_hours' => 10, 'assignment_id' => $this->assignment->id])->assertCreated()->json('project.id');
        $this->project = WorkItem::findOrFail($id);
    }

    private function mon(): CarbonImmutable
    {
        return $this->monday->addDays(7);
    }

    private function day(int $offset, float $hours): array
    {
        return ['date' => $this->mon()->addDays($offset)->toDateString(), 'hours' => $hours];
    }

    private function ticket(float $hours, string $title = 'Ticket'): Ticket
    {
        $id = $this->actingAs($this->owner)->postJson("/api/agency/projects/{$this->project->id}/tickets", ['title' => $title, 'description' => 'd', 'estimated_hours' => $hours])->assertCreated()->json('ticket.id');

        return Ticket::findOrFail($id);
    }

    private function save(array $payload)
    {
        return $this->actingAs($this->admin)->patchJson("/api/admin/projects/{$this->project->id}/timeline", $payload);
    }

    private function plan(array $days): void
    {
        $this->save(['days' => $days, 'due_date' => $this->mon()->addDays(11)->toDateString()])->assertOk();
    }

    public function test_an_employee_cannot_see_or_change_any_scheduling(): void
    {
        $this->plan([$this->day(0, 6), $this->day(1, 4)]);
        $ticket = $this->ticket(4);
        $id = $this->project->id;
        $days = ['days' => [$this->day(2, 3)]];
        $before = DB::table('work_item_allocations')->where('work_item_id', $id)->orderBy('work_date')->get(['work_date', 'hours'])->toArray();

        // The assigned employee, on their own active work.
        $this->actingAs($this->employee);
        $this->getJson('/api/admin/timeline-reviews')->assertForbidden();
        $this->getJson('/api/admin/timeline-reviews/count')->assertForbidden();
        $this->getJson("/api/admin/projects/{$id}/timeline")->assertForbidden();
        $this->patchJson("/api/admin/projects/{$id}/timeline", $days)->assertForbidden();
        $this->patchJson("/api/admin/projects/{$id}/timeline", ['tickets' => [['id' => $ticket->id, 'hours' => 8]], 'note' => 'I want more time.'])->assertForbidden();
        $this->postJson("/api/admin/projects/{$id}/timeline/start-review")->assertForbidden();
        $this->postJson("/api/admin/projects/{$id}/timeline/confirm")->assertForbidden();
        $this->postJson("/api/admin/projects/{$id}/timeline/request-changes", ['message' => 'Please change it.'])->assertForbidden();
        $this->patchJson("/api/admin/tickets/{$ticket->id}/hours", ['estimated_hours' => 8, 'reason' => 'I want more time.'])->assertForbidden();
        $this->postJson("/api/admin/projects/{$id}/hours/move", ['from_ticket_id' => $ticket->id, 'to_ticket_id' => $ticket->id + 1, 'hours' => 1, 'reason' => 'I want more time.'])->assertForbidden();
        $this->getJson("/api/agency/projects/{$id}/timeline")->assertForbidden();
        // The old employee endpoints are gone.
        $this->getJson("/api/work-items/{$id}/timeline")->assertNotFound();
        $this->patchJson("/api/work-items/{$id}/timeline", $days)->assertNotFound();
        $this->postJson("/api/work-items/{$id}/timeline/confirm")->assertNotFound();
        $this->getJson('/api/work-items/awaiting-timeline')->assertNotFound();

        $this->assertEquals($before, DB::table('work_item_allocations')->where('work_item_id', $id)->orderBy('work_date')->get(['work_date', 'hours'])->toArray());
        $this->assertSame('4.00', $ticket->fresh()->estimated_hours);
        $this->assertNotSame('confirmed', $this->project->fresh()->timeline_status);
    }

    public function test_no_employee_notification_links_to_a_scheduling_screen(): void
    {
        Notification::fake();
        $second = $this->actingAs($this->owner)->postJson('/api/agency/projects', ['title' => 'Second', 'description' => 'd', 'assignment_id' => $this->assignment->id])->assertCreated()->json('project.id');
        $this->actingAs($this->admin)->patchJson("/api/admin/projects/{$second}/timeline", ['days' => [$this->day(3, 2)], 'due_date' => $this->mon()->addDays(4)->toDateString()])->assertOk();
        $this->postJson("/api/admin/projects/{$second}/timeline/confirm")->assertOk();

        $mine = Notification::sent($this->employee, TimelineNotice::class);
        $this->assertCount(2, $mine);
        foreach ($mine as $notice) {
            $this->assertSame("/my-work/projects/{$second}", $notice->payload['url_path']);
        }
    }

    public function test_the_days_and_the_ticket_hours_are_saved_together(): void
    {
        $this->plan([$this->day(0, 6), $this->day(1, 4)]);
        $first = $this->ticket(6, 'First');
        $second = $this->ticket(4, 'Second');

        // Neither change fits on its own: fewer days than the tickets use, so both have to arrive together.
        $this->save(['days' => [$this->day(0, 5), $this->day(1, 3)], 'tickets' => [['id' => $first->id, 'hours' => 3], ['id' => $second->id, 'hours' => 5]], 'note' => 'Rebalanced the work.'])
            ->assertOk()->assertJsonPath('project.hours.total', 8)->assertJsonPath('project.hours.allocated', 8)->assertJsonPath('project.hours.remaining', 0)
            ->assertJsonPath('tickets.0.logged_hours', 0);

        $this->assertSame('3.00', $first->fresh()->estimated_hours);
        $this->assertSame('5.00', $second->fresh()->estimated_hours);
        $this->assertSame($this->mon()->toDateString(), $first->fresh()->start_date->toDateString());
        $this->assertSame($this->mon()->addDay()->toDateString(), $second->fresh()->due_date->toDateString());
        $this->assertSame(2, TicketEvent::where('type', 'hours_adjusted')->count());
        $this->assertSame(1, TimelineEvent::where('type', 'ticket_hours')->count());
    }

    public function test_ticket_hours_alone_leave_the_days_and_the_confirmation_alone(): void
    {
        $this->plan([$this->day(0, 6), $this->day(1, 4)]);
        $ticket = $this->ticket(2);
        $this->actingAs($this->admin)->postJson("/api/admin/projects/{$this->project->id}/timeline/confirm")->assertOk();
        // Work under way locks the days, but ticket hours can still move inside the total.
        $ticket->update(['status' => 'in_progress']);

        $this->save(['tickets' => [['id' => $ticket->id, 'hours' => 7]], 'note' => 'Bigger than expected.'])
            ->assertOk()->assertJsonPath('timeline.status', 'confirmed')->assertJsonPath('timeline.can_edit_days', false)->assertJsonPath('project.hours.remaining', 3);
        $this->assertSame('7.00', $ticket->fresh()->estimated_hours);
        $this->save(['days' => [$this->day(0, 6)]])->assertUnprocessable();
    }

    public function test_ticket_hours_must_fit_the_total_and_need_a_reason(): void
    {
        $this->plan([$this->day(0, 6), $this->day(1, 4)]);
        $first = $this->ticket(6, 'First');
        $second = $this->ticket(4, 'Second');

        $this->save(['tickets' => [['id' => $first->id, 'hours' => 8]], 'note' => 'Too much for the project.'])->assertUnprocessable()->assertJsonValidationErrors('tickets');
        $this->save(['tickets' => [['id' => $first->id, 'hours' => 5]]])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->save(['tickets' => [['id' => $first->id, 'hours' => 0]], 'note' => 'Nothing at all.'])->assertUnprocessable()->assertJsonValidationErrors('tickets.0.hours');
        $this->save(['tickets' => [['id' => 999999, 'hours' => 1]], 'note' => 'Not our ticket.'])->assertUnprocessable()->assertJsonValidationErrors('tickets.0.id');
        // Fewer days than the tickets need is refused, and nothing is half saved.
        $this->save(['days' => [$this->day(0, 5)]])->assertUnprocessable()->assertJsonValidationErrors('tickets');
        $this->save(['days' => [$this->day(0, 5)], 'tickets' => [['id' => $first->id, 'hours' => 4]], 'note' => 'Still too much.'])->assertUnprocessable()->assertJsonValidationErrors('tickets');
        $this->save([])->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->save(['due_date' => $this->mon()->addDays(20)->toDateString(), 'tickets' => [['id' => $first->id, 'hours' => 5]], 'note' => 'A date without days.'])->assertUnprocessable()->assertJsonValidationErrors('days');

        $this->assertSame(['6.00', '4.00'], [$first->fresh()->estimated_hours, $second->fresh()->estimated_hours]);
        $this->assertSame(10.0, (float) DB::table('work_item_allocations')->where('work_item_id', $this->project->id)->sum('hours'));
        $this->assertSame(0, TicketEvent::where('type', 'hours_adjusted')->count());

        // A finished ticket keeps its hours; sending its current value is not a change.
        $second->update(['status' => 'done']);
        $this->save(['tickets' => [['id' => $second->id, 'hours' => 2]], 'note' => 'It is finished.'])->assertUnprocessable()->assertJsonValidationErrors('tickets.0.hours');
        $this->save(['tickets' => [['id' => $second->id, 'hours' => 4], ['id' => $first->id, 'hours' => 5]], 'note' => 'One hour less.'])->assertOk()->assertJsonPath('project.hours.remaining', 1);
    }

    public function test_a_past_day_is_kept_as_it_is_while_later_days_change(): void
    {
        $this->plan([$this->day(0, 5), $this->day(1, 5)]);
        $this->travelTo($this->mon()->addDay()->setTime(9, 0));

        $this->save(['days' => [$this->day(0, 5), $this->day(2, 3)]])->assertOk()->assertJsonPath('project.hours.total', 8);
        // Changing what is already in the past is still refused.
        $this->save(['days' => [$this->day(0, 2), $this->day(2, 3)]])->assertUnprocessable()->assertJsonValidationErrors('days.0.date');
    }

    public function test_the_admin_payload_lists_days_beyond_the_due_date_so_it_can_move(): void
    {
        $this->plan([$this->day(0, 6)]);

        $admin = $this->actingAs($this->admin)->getJson("/api/admin/projects/{$this->project->id}/timeline")->assertOk()->json('days');
        $this->assertContains($this->mon()->addDays(30)->toDateString(), array_column($admin, 'date'));

        $agency = $this->actingAs($this->owner)->getJson("/api/agency/projects/{$this->project->id}/timeline")->assertOk()->json();
        $this->assertSame($this->project->fresh()->due_date->toDateString(), end($agency['days'])['date']);
        $this->assertFalse($agency['timeline']['can_edit']);
    }
}
