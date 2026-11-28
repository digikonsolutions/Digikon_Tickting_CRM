<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketSlaClock;
use App\Models\User;
use App\Services\Support\SlaSweeper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** Scenarios across the support ticket's life that used to leave a ticket, its clocks or its reminders in a wrong state. */
class SupportRegressionTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['support.employee_dispatch' => true]); // the capability model with dispatch switched on
        // The clock arithmetic below is worked out for a Monday to Friday, 09:00 to 18:00 week.
        config(['support.hours' => ['days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00'], 'support.sla' => [
            'urgent' => ['response' => 60, 'resolution' => 240], 'high' => ['response' => 240, 'resolution' => 540],
            'normal' => ['response' => 540, 'resolution' => 1620], 'low' => ['response' => 1080, 'resolution' => 2700],
        ]]);
        config(['support.timezone' => 'Asia/Karachi']);
        $this->buildFixture();
        // Monday 30 November 2026, 10:00 in Karachi.
        $this->at('2026-11-30 10:00');
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Karachi'));
    }

    private function staff(array $capabilities, string $name = 'Sam Staff'): User
    {
        return User::factory()->create(['role' => Role::Employee, 'name' => $name, 'staff_capabilities' => $capabilities, 'is_active' => true]);
    }

    private function newTicket(array $extra = []): Ticket
    {
        $ref = $this->actingAs($this->u['client'])->postJson('/api/agency/support/tickets', ['type' => 'technical_support', 'title' => 'Forms down', 'description' => 'It is broken.', 'expected_result' => 'Works.', 'details' => ['goal' => 'Leads'], ...$extra])->assertCreated()->json('ticket.ref');

        return Ticket::query()->where('ref', $ref)->firstOrFail();
    }

    private function go(User $who, Ticket $ticket, string $to, array $data = [])
    {
        return $this->actingAs($who)->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => $to, ...$data]);
    }

    private function clock(Ticket $ticket, string $kind): TicketSlaClock
    {
        return TicketSlaClock::query()->where('ticket_id', $ticket->id)->where('kind', $kind)->firstOrFail();
    }

    private function local(TicketSlaClock $clock): string
    {
        return $clock->due_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i');
    }

    private function toWaiting(User $staff, Ticket $ticket): void
    {
        $this->go($staff, $ticket, 'waiting_agency', ['waiting_reason' => 'Need access', 'follow_up_date' => '2026-12-10'])->assertOk();
    }

    public function test_a_reply_to_an_unassigned_waiting_ticket_returns_it_to_triage_not_in_progress(): void
    {
        $triage = $this->staff(['triage']);
        $ticket = $this->newTicket();
        $this->go($triage, $ticket, 'triage')->assertOk();
        $this->toWaiting($triage, $ticket);

        // Staff are offered only the step that keeps an owner rule intact.
        $offered = collect($this->actingAs($triage)->getJson("/api/staff/tickets/{$ticket->ref}")->json('ticket.allowed_transitions'))->pluck('to')->all();
        $this->assertSame(['triage'], $offered);
        $this->go($triage, $ticket, 'in_progress')->assertUnprocessable();

        $this->actingAs($this->u['client'])->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Here is the access'])->assertCreated();
        $this->assertSame('triage', $ticket->fresh()->status);
        $this->assertNull($this->clock($ticket, 'resolution')->paused_at);
    }

    public function test_a_reply_to_an_assigned_waiting_ticket_still_resumes_the_work(): void
    {
        $builder = $this->staff(['builder', 'triage']);
        $ticket = $this->newTicket();
        $this->go($builder, $ticket, 'triage')->assertOk();
        $this->go($builder, $ticket, 'assigned', ['assigned_to_id' => $builder->id])->assertOk();
        $this->toWaiting($builder, $ticket);

        $offered = collect($this->actingAs($builder)->getJson("/api/staff/tickets/{$ticket->ref}")->json('ticket.allowed_transitions'))->pluck('to')->all();
        $this->assertSame(['in_progress'], $offered);
        $this->actingAs($this->u['client'])->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Done'])->assertCreated();
        $this->assertSame('in_progress', $ticket->fresh()->status);
    }

    public function test_changing_priority_while_waiting_keeps_the_clock_paused(): void
    {
        $manager = $this->staff(['triage']);
        $ticket = $this->newTicket();
        $this->go($manager, $ticket, 'triage')->assertOk();
        $this->at('2026-11-30 12:00');
        $this->toWaiting($manager, $ticket);

        $this->actingAs($manager)->patchJson("/api/staff/tickets/{$ticket->ref}", ['priority' => 'high'])->assertOk();

        $clock = $this->clock($ticket, 'resolution');
        $this->assertNotNull($clock->paused_at, 'still waiting for the agency, so still paused');
        // High allows 540 business minutes; 120 were used before the pause.
        $this->assertSame(420, $clock->remaining_minutes);
        $this->at('2026-12-07 17:00');
        $this->assertSame(0, app(SlaSweeper::class)->sweep()['breached']);
    }

    public function test_changing_priority_after_a_wait_keeps_the_time_the_wait_gave_back(): void
    {
        $manager = $this->staff(['builder', 'triage']);
        $ticket = $this->newTicket();
        $this->go($manager, $ticket, 'triage')->assertOk();
        $this->go($manager, $ticket, 'assigned', ['assigned_to_id' => $manager->id])->assertOk();
        $this->at('2026-11-30 12:00');
        $this->toWaiting($manager, $ticket);
        // Three business days pass while the agency is quiet.
        $this->at('2026-12-03 12:00');
        $this->go($manager, $ticket, 'in_progress')->assertOk();

        $this->actingAs($manager)->patchJson("/api/staff/tickets/{$ticket->ref}", ['priority' => 'high'])->assertOk();

        // 540 minutes of work from Monday 10:00 is Tuesday 10:00; the three days waited move it to Friday 10:00.
        $this->assertSame('2026-12-04 10:00', $this->local($this->clock($ticket, 'resolution')));
    }

    public function test_resolving_without_a_reply_leaves_no_clock_running(): void
    {
        $builder = $this->staff(['builder', 'triage']);
        $ticket = $this->newTicket();
        $this->go($builder, $ticket, 'triage')->assertOk();
        $this->go($builder, $ticket, 'assigned', ['assigned_to_id' => $builder->id])->assertOk();
        $this->go($builder, $ticket, 'in_progress')->assertOk();
        $this->go($builder, $ticket, 'resolved', ['resolution_summary' => 'Fixed.', 'resolution_category' => 'fixed'])->assertOk();

        $this->assertNotNull($this->clock($ticket, 'response')->met_at);
        $this->assertNotNull($this->clock($ticket, 'resolution')->met_at);
        $this->assertNull($this->actingAs($this->u['owner'])->getJson("/api/agency/support/tickets/{$ticket->ref}")->json('ticket.respond_by'));
    }

    public function test_rejecting_stops_the_clocks_and_reopening_starts_a_new_resolution_clock(): void
    {
        $manager = $this->staff(['delivery_manager']);
        $ticket = $this->newTicket();
        $this->go($manager, $ticket, 'rejected', ['reason' => 'Not something we offer.'])->assertOk();
        $this->assertNotNull($this->clock($ticket, 'response')->met_at);
        $this->assertNotNull($this->clock($ticket, 'resolution')->met_at);

        $this->at('2026-12-02 10:00');
        $this->go($manager, $ticket, 'triage', ['reason' => 'We can help after all.'])->assertOk();
        $this->assertNull($this->clock($ticket, 'resolution')->met_at);
        $this->assertSame('2026-12-07 10:00', $this->local($this->clock($ticket, 'resolution')));
    }

    public function test_converting_to_a_project_stops_the_clocks(): void
    {
        $manager = $this->staff(['delivery_manager']);
        $ticket = $this->newTicket();
        $this->actingAs($manager)->postJson("/api/staff/tickets/{$ticket->ref}/convert", ['to' => 'project', 'assignment_id' => $this->project->assignment_id])->assertOk();

        $this->assertSame(0, TicketSlaClock::query()->where('ticket_id', $ticket->id)->whereNull('met_at')->count());
    }

    public function test_the_deadline_sort_puts_finished_tickets_last(): void
    {
        $manager = $this->staff(['triage', 'delivery_manager']);
        $finished = $this->newTicket(['title' => 'Old and finished']);
        // A ticket finished before the clocks were stopped on rejection.
        $finished->forceFill(['status' => 'rejected'])->save();
        $this->at('2026-12-02 10:00');
        $open = $this->newTicket(['title' => 'Open']);

        $this->actingAs($manager)->getJson('/api/staff/tickets?sort=sla')->assertOk()
            ->assertJsonPath('tickets.0.ref', $open->ref)
            ->assertJsonPath('tickets.1.ref', $finished->ref);
    }

    public function test_a_second_wait_gets_its_own_reminder(): void
    {
        $builder = $this->staff(['builder', 'triage']);
        $ticket = $this->newTicket();
        $this->go($builder, $ticket, 'triage')->assertOk();
        $this->go($builder, $ticket, 'assigned', ['assigned_to_id' => $builder->id])->assertOk();
        $this->toWaiting($builder, $ticket);
        $this->at('2026-12-03 10:00');
        $this->assertSame(1, app(SlaSweeper::class)->sweep()['reminders']);
        $this->assertSame(0, app(SlaSweeper::class)->sweep()['reminders']);

        $this->go($builder, $ticket, 'in_progress')->assertOk();
        $this->at('2026-12-04 10:00');
        $this->toWaiting($builder, $ticket);
        $this->at('2026-12-09 10:00');
        $this->assertSame(1, app(SlaSweeper::class)->sweep()['reminders']);
        $this->assertSame(2, TicketEvent::query()->where('ticket_id', $ticket->id)->where('type', 'waiting_reminder')->count());
    }

    public function test_a_ticket_that_is_open_again_still_counts_as_reopened_in_the_reports(): void
    {
        $manager = $this->staff(['delivery_manager']);
        [$kept, $reopened] = [$this->newTicket(), $this->newTicket()];
        foreach ([$kept, $reopened] as $ticket) {
            $ticket->forceFill(['status' => 'resolved', 'resolved_at' => now(), 'resolution_summary' => 'Done', 'resolution_category' => 'fixed'])->save();
        }
        $this->go($manager, $reopened, 'triage', ['reason' => 'Still broken.'])->assertOk();

        $this->assertEquals(50, $this->actingAs($manager)->getJson('/api/staff/dashboard')->assertOk()->json('kpis.reopen_rate_percent'));
    }

    public function test_the_builder_cannot_pass_their_own_critical_ticket_through_qa(): void
    {
        $builder = $this->staff(['builder', 'qa', 'delivery_manager'], 'Builder');
        $reviewer = $this->staff(['qa'], 'Reviewer');
        $ticket = $this->newTicket(['type' => 'critical_incident', 'details' => ['what_down' => 'x', 'since' => 'y', 'revenue_impact' => 'z', 'emergency_phone' => '1']]);
        $this->go($builder, $ticket, 'triage')->assertOk();
        $this->go($builder, $ticket, 'assigned', ['assigned_to_id' => $builder->id])->assertOk();
        $this->go($builder, $ticket, 'in_progress')->assertOk();
        $this->go($builder, $ticket, 'qa', ['reviewer_id' => $reviewer->id])->assertOk();

        $result = ['items' => [['list' => 'regression', 'label' => 'Checked', 'result' => 'pass']], 'resolution_summary' => 'Fixed.', 'resolution_category' => 'fixed'];
        $this->actingAs($builder)->postJson("/api/staff/tickets/{$ticket->ref}/qa", $result)->assertForbidden();
        $this->actingAs($reviewer)->postJson("/api/staff/tickets/{$ticket->ref}/qa", $result)->assertOk()->assertJsonPath('status', 'resolved');
    }

    public function test_work_in_hand_cannot_be_left_without_an_owner(): void
    {
        $manager = $this->staff(['builder', 'triage']);
        $ticket = $this->newTicket();
        $this->go($manager, $ticket, 'triage')->assertOk();
        $this->go($manager, $ticket, 'assigned', ['assigned_to_id' => $manager->id])->assertOk();

        $this->actingAs($manager)->postJson("/api/staff/tickets/{$ticket->ref}/assign", ['assigned_to_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to_id');
        $this->assertSame($manager->id, $ticket->fresh()->assigned_to_id);
    }

    public function test_only_someone_with_the_qa_capability_can_be_the_reviewer(): void
    {
        $manager = $this->staff(['triage']);
        $ticket = $this->newTicket();

        $this->actingAs($manager)->postJson("/api/staff/tickets/{$ticket->ref}/assign", ['reviewer_id' => $manager->id])
            ->assertUnprocessable()->assertJsonValidationErrors('reviewer_id');
    }

    public function test_recurring_tickets_stop_while_the_agency_is_suspended(): void
    {
        $this->actingAs($this->u['owner'])->postJson('/api/agency/support/recurring', ['type' => 'technical_support', 'title' => 'Weekly check', 'description' => 'Check it.', 'expected_result' => 'Fine.', 'details' => ['goal' => 'Health'], 'frequency' => 'weekly', 'start_on' => now()->toDateString()])->assertCreated();
        $this->u['owner']->agency->update(['status' => 'suspended']);

        $this->artisan('tickets:run-recurring')->assertSuccessful();

        $this->assertSame(0, Ticket::query()->where('title', 'Weekly check')->count());
        $this->assertSame(1, DB::table('recurring_ticket_schedules')->count());
    }

    public function test_answers_the_form_does_not_ask_for_are_refused(): void
    {
        $this->actingAs($this->u['client'])->postJson('/api/agency/support/tickets', ['type' => 'technical_support', 'title' => 'T', 'description' => 'D', 'expected_result' => 'E', 'details' => ['goal' => 'Leads', 'extra' => ['nested' => 'x']]])
            ->assertUnprocessable()->assertJsonValidationErrors('details');
    }

    public function test_answers_come_back_with_the_questions_that_were_asked(): void
    {
        $ticket = $this->newTicket(['details' => ['goal' => 'Capture leads', 'tried' => 'Reloading']]);
        $expected = [['label' => 'What are you trying to do?', 'value' => 'Capture leads'], ['label' => 'What have you tried?', 'value' => 'Reloading']];

        $this->actingAs($this->u['owner'])->getJson("/api/agency/support/tickets/{$ticket->ref}")->assertJsonPath('ticket.answers', $expected);
        $this->actingAs($this->staff(['triage']))->getJson("/api/staff/tickets/{$ticket->ref}")->assertJsonPath('ticket.answers', $expected);
    }
}
