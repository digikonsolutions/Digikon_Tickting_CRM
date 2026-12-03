<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AgencyContract;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\PlanHours;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** Work the shared team does without a project: assigning, timing, the plan's hours, and what the agency never sees. */
class SharedTeamTicketTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    private User $ads;

    private AgencyContract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.require_check_in_for_work' => false]);
        $this->at('2026-11-16 10:00');
        $this->buildFixture();
        Notification::fake();
        $this->ads = User::factory()->create(['role' => Role::Employee, 'name' => 'Ada Ads', 'is_active' => true]);
        $this->ads->employeeProfile()->create(['department' => 'ads']);
        $this->contract = AgencyContract::create(['agency_id' => $this->agency->id, 'plan_name' => 'Builder', 'status' => 'active', 'hours_per_month' => 5, 'start_date' => '2026-11-01', 'end_date' => '2026-12-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        $now = CarbonImmutable::parse($time, config('app.timezone'));
        CarbonImmutable::setTestNow($now);
        Carbon::setTestNow(Carbon::parse($time, config('app.timezone')));
    }

    private function as(User $who): static
    {
        // The running timer is remembered on the request, which a test reuses.
        request()->attributes->remove('running-timer:'.$who->id);

        return $this->actingAs($who->fresh());
    }

    private function newTicket(string $service = 'meta_ads'): Ticket
    {
        $ref = $this->as($this->u['owner'])->postJson('/api/agency/support/tickets', [
            'type' => 'technical_support', 'service' => $service, 'title' => 'Run a leads campaign', 'description' => 'We need more leads.',
            'expected_result' => 'Leads coming in.', 'details' => ['goal' => 'Receive leads'],
        ])->assertCreated()->json('ticket.ref');

        return Ticket::query()->where('ref', $ref)->firstOrFail();
    }

    /** Assigned to the ads employee and moved to In progress by them. */
    private function inProgress(string $service = 'meta_ads'): Ticket
    {
        $ticket = $this->newTicket($service);
        $this->as($this->u['admin'])->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'triage'])->assertOk();
        $this->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'assigned', 'assigned_to_id' => $this->ads->id])->assertOk();
        $this->as($this->ads)->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'in_progress'])->assertOk();

        return $ticket->fresh();
    }

    private function used(): int
    {
        return app(PlanHours::class)->usedMinutes($this->agency->id, PlanHours::period($this->contract));
    }

    public function test_a_meta_ads_ticket_goes_from_request_to_finished_with_time_and_no_project(): void
    {
        $ticket = $this->newTicket();
        $this->assertNull($ticket->work_item_id);
        $this->as($this->u['admin'])->postJson("/api/staff/tickets/{$ticket->ref}/assignee-suggestion")->assertOk()->assertJsonPath('suggestions.0.id', $this->ads->id);
        $this->getJson('/api/staff/tickets?service=meta_ads')->assertOk()->assertJsonPath('tickets.0.ref', $ticket->ref);
        $this->assertCount(0, $this->getJson('/api/staff/tickets?service=google_ads')->assertOk()->json('tickets'));
        $this->assertContains('meta_ads', array_column($this->getJson('/api/staff/people')->assertOk()->json('services'), 'key'));

        $this->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'triage'])->assertOk();
        $this->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'assigned', 'assigned_to_id' => $this->ads->id])->assertOk();

        $this->as($this->ads)->getJson('/api/staff/tickets')->assertOk()->assertJsonPath('tickets.0.ref', $ticket->ref);
        $this->postJson("/api/tickets/{$ticket->id}/time/start")->assertUnprocessable()->assertJsonValidationErrors('ticket'); // not started yet
        $this->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'in_progress'])->assertOk();
        $this->getJson("/api/staff/tickets/{$ticket->ref}")->assertOk()->assertJsonPath('ticket.timer.running', false);
        $this->postJson("/api/tickets/{$ticket->id}/time/start")->assertCreated()->assertJsonPath('entry.ticket.key', $ticket->ref)->assertJsonPath('entry.ticket.support', true);
        $this->as($this->ads)->getJson("/api/staff/tickets/{$ticket->ref}")->assertJsonPath('ticket.timer.running', true);

        $this->at('2026-11-16 11:30');
        $this->as($this->ads)->postJson('/api/time/stop')->assertOk()->assertJsonPath('entry.minutes', 90);
        $this->postJson("/api/staff/tickets/{$ticket->ref}/time", ['minutes' => 30, 'activity' => 'work'])->assertSuccessful();
        $this->getJson("/api/staff/tickets/{$ticket->ref}/time")->assertOk()->assertJsonPath('time.actual_minutes', 120)->assertJsonPath('time.uses_plan_hours', true)->assertJsonCount(2, 'time.entries');
        $this->assertSame(120, $this->used());
        $this->getJson('/api/time/week')->assertOk()->assertJsonPath('tickets.0.key', $ticket->ref)->assertJsonPath('tickets.0.support', true);

        $this->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'resolved', 'resolution_summary' => 'Campaign is live.', 'resolution_category' => 'configuration_updated'])->assertOk();
        $this->assertSame('resolved', $ticket->fresh()->status);

        // The agency never sees the time, by either door.
        $this->assertSame(0, DB::table('ticket_events')->where('ticket_id', $ticket->id)->where('type', 'time_logged')->where('visibility', 'public')->count());
        $this->as($this->u['owner'])->getJson("/api/tickets/{$ticket->id}/time")->assertNotFound();
    }

    public function test_a_web_or_ads_ticket_asks_its_own_questions_and_keeps_the_answers(): void
    {
        $form = $this->as($this->u['owner'])->getJson('/api/agency/support/form')->assertOk();
        $this->assertSame(['web_new', 'web_changes'], array_column($form->json('service_questions.web'), 'key'));
        $this->assertSame(['meta_ads'], array_column($form->json('service_questions.meta_ads'), 'key'));
        $this->assertNull($form->json('service_questions.ghl'));

        $body = ['type' => 'technical_support', 'service' => 'meta_ads', 'title' => 'Ads', 'description' => 'Leads please.', 'expected_result' => 'Leads.', 'details' => ['goal' => 'Receive leads'], 'service_type' => 'meta_ads'];
        $this->postJson('/api/agency/support/tickets', [...$body, 'service_answers' => ['goal' => 'nonsense']])->assertUnprocessable()->assertJsonValidationErrors('service_answers.goal');
        $this->postJson('/api/agency/support/tickets', [...$body, 'service' => 'ghl', 'service_answers' => ['goal' => 'leads']])->assertUnprocessable()->assertJsonValidationErrors('service_type');

        $response = $this->postJson('/api/agency/support/tickets', [...$body, 'service_answers' => ['goal' => 'leads', 'placements' => ['facebook', 'instagram'], 'audience' => 'Lahore']])->assertCreated();
        $answers = collect($this->getJson('/api/agency/support/tickets/'.$response->json('ticket.ref'))->assertOk()->json('ticket.answers'))->pluck('value', 'label');
        $this->assertSame(['Meta ads (Facebook and Instagram)', 'Leads', 'Facebook, Instagram', 'Lahore'], [$answers['What was asked for'], $answers['Goal'], $answers['Where the ads show'], $answers['Target audience and location']]);
    }

    public function test_a_timer_stops_when_the_work_stops_or_moves_to_someone_else(): void
    {
        $ticket = $this->inProgress();
        $running = fn (): int => TimeEntry::query()->whereNull('ended_at')->count();

        $this->postJson("/api/tickets/{$ticket->id}/time/start")->assertCreated();
        $this->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'waiting_agency', 'waiting_reason' => 'Need the ad account invite.', 'follow_up_date' => '2026-11-18'])->assertOk();
        $this->assertSame(0, $running());

        $this->as($this->ads)->postJson("/api/staff/tickets/{$ticket->ref}/transition", ['to' => 'in_progress'])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/time/start")->assertCreated();
        $this->as($this->u['admin'])->postJson("/api/staff/tickets/{$ticket->ref}/assign", ['assigned_to_id' => $this->u['employee']->id])->assertOk();
        $this->assertSame(0, $running());
        $this->as($this->ads)->postJson("/api/tickets/{$ticket->id}/time/start")->assertNotFound();
    }

    public function test_browsing_is_recorded_while_a_ticket_without_a_project_is_timed(): void
    {
        $ticket = $this->inProgress();
        $work = app(\App\Services\WorkContext::class);
        $this->assertNull($work->current($this->ads));

        $this->postJson("/api/tickets/{$ticket->id}/time/start")->assertCreated();
        $this->assertSame([$ticket->id, null, $ticket->ref], [$work->current($this->ads)['ticket_id'], $work->current($this->ads)['work_item_id'], $work->current($this->ads)['ticket_key']]);

        $this->at('2026-11-16 11:00');
        $this->postJson('/api/time/stop')->assertOk();
        $this->assertNull($work->current($this->ads));
        $now = \Carbon\CarbonImmutable::now();
        $periods = $work->periods($this->ads, $now->subDay(), $now);
        $this->assertSame($ticket->id, $work->at($periods, $now->subMinutes(30))['ticket_id']);
        $this->assertNull($work->at($periods, $now->addMinute()));
    }

    public function test_team_time_empties_the_plan_which_stops_the_timer_and_further_time(): void
    {
        $ticket = $this->inProgress('google_ads');
        $this->postJson("/api/staff/tickets/{$ticket->ref}/time", ['minutes' => 240])->assertSuccessful();
        $this->postJson("/api/staff/tickets/{$ticket->ref}/time", ['minutes' => 90])->assertUnprocessable()->assertJsonValidationErrors('minutes');

        $this->postJson("/api/tickets/{$ticket->id}/time/start")->assertCreated();
        $this->at('2026-11-16 11:05');
        $this->artisan('plans:check-hours')->assertSuccessful();

        $this->assertSame('expired', $this->contract->fresh()->status);
        $this->assertSame(0, TimeEntry::query()->whereNull('ended_at')->count());
        $this->as($this->ads)->postJson("/api/tickets/{$ticket->id}/time/start")->assertUnprocessable()->assertJsonValidationErrors('ticket');
        $this->postJson("/api/staff/tickets/{$ticket->ref}/time", ['minutes' => 10])->assertUnprocessable()->assertJsonValidationErrors('minutes');
    }

    public function test_free_work_and_other_support_services_leave_the_plan_alone(): void
    {
        $free = $this->inProgress();
        $free->forceFill(['billing_status' => 'complimentary'])->save();
        $this->postJson("/api/staff/tickets/{$free->ref}/time", ['minutes' => 400])->assertSuccessful();

        $ghl = $this->inProgress('ghl');
        $this->postJson("/api/staff/tickets/{$ghl->ref}/time", ['minutes' => 60])->assertSuccessful();
        $this->postJson("/api/tickets/{$ghl->id}/time/start")->assertCreated();
        $this->at('2026-11-16 17:00');
        $this->artisan('plans:check-hours')->assertSuccessful();

        $this->assertSame(0, $this->used());
        $this->assertSame('active', $this->contract->fresh()->status);
        $this->assertSame(1, TimeEntry::query()->whereNull('ended_at')->count());
        $this->as($this->ads)->getJson("/api/staff/tickets/{$ghl->ref}/time")->assertJsonPath('time.uses_plan_hours', false);
    }

    public function test_the_dedicated_employee_still_comes_first_for_ghl_but_not_for_ads(): void
    {
        EmployeeAssignment::query()->where('employee_id', $this->u['employee']->id)->where('agency_id', $this->agency->id)->firstOrFail();
        $this->u['employee']->employeeProfile()->updateOrCreate([], ['department' => 'ghl']);

        $ghl = $this->newTicket('ghl');
        $this->as($this->u['admin'])->postJson("/api/staff/tickets/{$ghl->ref}/assignee-suggestion")->assertJsonPath('suggestions.0.id', $this->u['employee']->id);
        $meta = $this->newTicket();
        $this->as($this->u['admin'])->postJson("/api/staff/tickets/{$meta->ref}/assignee-suggestion")->assertJsonPath('suggestions.0.id', $this->ads->id);
    }
}
