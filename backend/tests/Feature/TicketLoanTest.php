<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\BrowserHistoryEvent;
use App\Models\MonitoringConsent;
use App\Models\Ticket;
use App\Models\TicketLoan;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkSnapshot;
use App\Services\EmployeeQueuePlanner;
use App\Services\Support\StaffCapability;
use App\Services\WorkItemScheduler;
use App\Services\UserAccountService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** A manager lends an unstarted ticket of a full employee to a free employee of another of their agencies. */
class TicketLoanTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $manager;

    private User $sara;

    private User $bilal;

    private User $alphaOwner;

    private User $betaOwner;

    private Agency $alpha;

    private Agency $beta;

    private WorkItem $project;

    private Ticket $kept;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        // A Wednesday morning, before the booking cut-off.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', config('app.timezone')));
        $this->setUpWeek();

        $this->manager = $this->makeEmployee('Mona Manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);
        $this->sara = $this->makeEmployee('Sara');
        $this->bilal = $this->makeEmployee('Bilal');
        [$this->alpha, $this->alphaOwner] = $this->agency('Alpha');
        [$this->beta, $this->betaOwner] = $this->agency('Beta');
        // Sara has 3 h booked for Alpha today; Bilal is full with two Beta tickets.
        $this->book($this->hold($this->sara, $this->alpha, $this->alphaOwner), 'scheduled', [[$this->today, 3]]);
        $this->project = $this->book($this->hold($this->bilal, $this->beta, $this->betaOwner), 'scheduled', [[$this->today, 6]]);
        $this->kept = $this->add('Homepage', 3);
        $this->ticket = $this->add('Booking form', 3);
    }

    /** @return array{Agency, User} */
    private function agency(string $name): array
    {
        $agency = $this->makeAgency($name);
        $agency->profile()->updateOrCreate([], ['account_manager_id' => $this->manager->id]);

        return [$agency, $this->makeOwner($agency, "{$name} owner")];
    }

    private function add(string $title, float $hours): Ticket
    {
        return Ticket::findOrFail($this->actingAs($this->manager)
            ->postJson("/api/manager/projects/{$this->project->id}/tickets", ['title' => $title, 'description' => 'Build it.', 'estimated_hours' => $hours])
            ->assertCreated()->json('ticket.id'));
    }

    private function lend(?Ticket $ticket = null, ?User $helper = null)
    {
        return $this->actingAs($this->manager)->postJson('/api/manager/tickets/'.($ticket ?? $this->ticket)->id.'/loan', [
            'helper_id' => ($helper ?? $this->sara)->id, 'from' => $this->today->toDateString(), 'reason' => 'Bilal is full today.',
        ]);
    }

    /** @return array<string, float> "name date" => hours of the Beta project */
    private function rows(): array
    {
        return DB::table('work_item_allocations as a')->join('users as u', 'u.id', '=', 'a.employee_id')
            ->where('a.work_item_id', $this->project->id)->orderBy('a.work_date')->orderBy('u.name')->get(['u.name', 'a.work_date', 'a.hours'])
            ->mapWithKeys(fn (object $r): array => [$r->name.' '.substr((string) $r->work_date, 0, 10) => (float) $r->hours])->all();
    }

    /** @return array<string, mixed> */
    private function dayOf(User $person): array
    {
        $day = $this->actingAs($this->manager)->getJson('/api/manager/day')->assertOk();

        return collect($day->json('people'))->firstWhere('employee.id', $person->id);
    }

    /** @return list<int> */
    private function mine(User $employee): array
    {
        return collect($this->actingAs($employee)->getJson('/api/work-items/mine/tickets')->assertOk()->json('tickets'))->pluck('id')->sort()->values()->all();
    }

    public function test_a_free_employee_takes_a_full_colleagues_ticket(): void
    {
        $today = $this->today->toDateString();
        $helpers = $this->actingAs($this->manager)->getJson("/api/manager/tickets/{$this->ticket->id}/helpers?from={$today}")->assertOk()->json('helpers');
        $this->assertSame('Sara', $helpers[0]['employee']['name']);
        $this->assertEquals([['date' => $today, 'hours' => 3]], $helpers[0]['days']);

        $this->lend()->assertCreated()->assertJsonPath('loan.helper', 'Sara');

        // The project still adds up to 6 h; Sara now does 3 of them.
        $this->assertEquals(["Bilal {$today}" => 3, "Sara {$today}" => 3], $this->rows());
        $this->assertEquals(6, $this->project->fresh()->scheduledHours());
        $this->assertEquals(6, $this->dayOf($this->sara)['booked']);
        $this->assertEquals(3, $this->dayOf($this->bilal)['booked']);
        $lent = collect($this->dayOf($this->sara)['tickets'])->firstWhere('id', $this->ticket->id);
        $this->assertSame('Beta', $lent['support_for']);

        $this->assertSame([$this->ticket->id], $this->mine($this->sara));
        $this->assertSame([$this->kept->id, $this->ticket->id], $this->mine($this->bilal));
        $this->assertSame($today, $this->kept->fresh()->start_date->toDateString());
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->sara->id]);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->bilal->id]);
    }

    public function test_the_helper_works_the_ticket_and_the_project_employee_cannot(): void
    {
        $this->lend()->assertCreated();
        $url = "/api/tickets/{$this->ticket->id}";

        $this->actingAs($this->bilal)->postJson("{$url}/transitions", ['action' => 'start'])->assertNotFound();
        $this->actingAs($this->bilal)->postJson("{$url}/comments", ['body' => 'The form goes under the hero.'])->assertCreated();
        $this->actingAs($this->sara)->postJson("{$url}/transitions", ['action' => 'start'])->assertOk();
        $this->actingAs($this->sara)->postJson("{$url}/comments", ['body' => 'On it.'])->assertCreated();
        $week = $this->actingAs($this->sara)->getJson('/api/time/week')->assertOk();
        $this->assertStringContainsString('Booking form', $week->getContent());
    }

    public function test_the_borrowing_agency_sees_a_helper_named_as_support(): void
    {
        $this->lend()->assertCreated();
        $this->actingAs($this->sara)->postJson("/api/tickets/{$this->ticket->id}/comments", ['body' => 'On it.'])->assertCreated();

        $comments = $this->actingAs($this->betaOwner)->getJson("/api/tickets/{$this->ticket->id}/comments")->assertOk()->json('comments');
        $this->assertSame('support', $comments[0]['user']['role']);
        $this->assertStringStartsWith('Sara (', $comments[0]['user']['name']);
        // The record of the lending names nobody.
        $timeline = $this->actingAs($this->betaOwner)->getJson("/api/tickets/{$this->ticket->id}/timeline")->assertOk()->getContent();
        $this->assertStringNotContainsString('Mona', $timeline);
    }

    public function test_neither_agency_sees_the_helpers_screen_from_the_lent_ticket(): void
    {
        Storage::fake('local');
        config(['monitoring.agency_sharing_since' => '4.0', 'monitoring.version' => '4.1']);
        DB::table('employee_assignments')->update(['started_at' => $this->today->subDays(10)]);
        foreach ([$this->sara, $this->bilal] as $person) {
            MonitoringConsent::create(['user_id' => $person->id, 'policy_version' => '4.1', 'accepted_at' => $this->today->subDays(5)]);
        }
        $this->lend()->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 11:00', config('app.timezone')));
        $work = ['work_item_id' => $this->project->id, 'ticket_id' => $this->ticket->id];
        BrowserHistoryEvent::query()->insert([
            'user_id' => $this->sara->id, 'client_event_id' => 'e1', 'event_type' => 'navigated', 'tab_session_id' => 's', 'url' => 'https://beta-secret.example/x',
            'domain' => 'beta-secret.example', 'title' => 'x', 'duration_seconds' => 60, 'occurred_at' => now()->subMinutes(30), ...$work,
        ]);
        Storage::disk('local')->put('snapshots/a.jpg', 'picture');
        $picture = WorkSnapshot::create(['user_id' => $this->sara->id, 'captured_at' => now()->subMinutes(30), 'domain' => 'beta-secret.example', 'disk' => 'local', 'path' => 'snapshots/a.jpg', 'mime' => 'image/jpeg', 'size_bytes' => 7, ...$work]);

        // Her own browsing, not on the lent ticket, is still shared with her agency: the filter is what hides the rest.
        BrowserHistoryEvent::query()->insert([
            'user_id' => $this->sara->id, 'client_event_id' => 'e2', 'event_type' => 'navigated', 'tab_session_id' => 's', 'url' => 'https://alpha-visit.example/x',
            'domain' => 'alpha-visit.example', 'title' => 'x', 'duration_seconds' => 60, 'occurred_at' => now()->subMinutes(10),
        ]);
        $this->assertStringContainsString('alpha-visit', $this->actingAs($this->alphaOwner)->getJson('/api/agency/monitoring/browsing')->getContent());
        $this->assertStringNotContainsString('alpha-visit', $this->actingAs($this->betaOwner)->getJson('/api/agency/monitoring/browsing')->getContent());

        foreach ([$this->alphaOwner, $this->betaOwner] as $owner) {
            foreach (['browsing', 'snapshots', 'overview'] as $page) {
                $this->assertStringNotContainsString('beta-secret', $this->actingAs($owner)->getJson("/api/agency/monitoring/{$page}")->assertOk()->getContent());
            }
            $this->actingAs($owner)->getJson('/api/agency/monitoring/snapshots')->assertJsonCount(0, 'snapshots');
            $this->actingAs($owner)->get("/api/agency/monitoring/snapshots/{$picture->id}/image")->assertNotFound();
        }
    }

    public function test_the_manager_takes_an_unstarted_ticket_back(): void
    {
        $today = $this->today->toDateString();
        $this->lend()->assertCreated();
        $loan = TicketLoan::firstOrFail();

        $this->actingAs($this->manager)->deleteJson("/api/manager/loans/{$loan->id}")->assertOk();

        $this->assertEquals(["Bilal {$today}" => 6], $this->rows());
        $this->assertNull($this->ticket->fresh()->helper_id);
        $this->assertSame($today, $this->ticket->fresh()->start_date->toDateString());
        $this->assertSame([], $this->mine($this->sara));
        $this->actingAs($this->manager)->deleteJson("/api/manager/loans/{$loan->id}")->assertStatus(422);
    }

    public function test_started_work_stays_with_the_helper(): void
    {
        $this->lend()->assertCreated();
        $this->actingAs($this->sara)->postJson("/api/tickets/{$this->ticket->id}/transitions", ['action' => 'start'])->assertOk();

        $this->actingAs($this->manager)->deleteJson('/api/manager/loans/'.TicketLoan::firstOrFail()->id)->assertStatus(422);
        $this->assertSame($this->sara->id, $this->ticket->fresh()->helper_id);
    }

    public function test_the_agencys_changes_leave_the_helpers_hours_alone(): void
    {
        $today = $this->today->toDateString();
        $this->lend()->assertCreated();

        $this->actingAs($this->betaOwner)->patchJson("/api/agency/tickets/{$this->ticket->id}", ['estimated_hours' => 2])->assertStatus(422);
        $this->actingAs($this->betaOwner)->patchJson("/api/agency/tickets/{$this->kept->id}", ['estimated_hours' => 2])->assertOk();
        $this->assertEquals(["Bilal {$today}" => 3, "Sara {$today}" => 3], $this->rows());
        // The helper's own project cannot book over the hours they were lent.
        $this->actingAs($this->manager)->getJson("/api/manager/tickets/{$this->kept->id}/helpers?from={$today}")->assertOk()->assertJsonPath('helpers.0.days.0.date', $this->today->addDay()->toDateString());
    }

    public function test_cancelling_a_lent_ticket_returns_its_hours(): void
    {
        $this->lend()->assertCreated();

        $this->actingAs($this->betaOwner)->deleteJson("/api/agency/tickets/{$this->ticket->id}")->assertOk();

        $this->assertEquals(["Bilal {$this->today->toDateString()}" => 6], $this->rows());
        $this->assertNull($this->ticket->fresh()->helper_id);
        $this->assertNotNull(TicketLoan::firstOrFail()->ended_at);
    }

    public function test_a_deactivated_helper_gives_the_ticket_back(): void
    {
        $this->lend()->assertCreated();
        $admin = User::factory()->create(['role' => \App\Enums\Role::Admin]);

        $this->actingAs($admin)->patchJson("/api/admin/users/{$this->sara->id}", ['is_active' => false])->assertOk();

        $this->assertEquals(["Bilal {$this->today->toDateString()}" => 6], $this->rows());
        $this->assertNull($this->ticket->fresh()->helper_id);
        $this->assertSame($this->today->toDateString(), $this->ticket->fresh()->start_date->toDateString());
    }

    public function test_replanning_and_project_changes_keep_the_helpers_hours(): void
    {
        $today = $this->today->toDateString();
        $this->lend()->assertCreated();
        $planner = app(EmployeeQueuePlanner::class);

        $planner->replan($this->bilal, null, $this->manager);
        $planner->replan($this->sara, null, $this->manager);

        $this->assertEquals(3, $this->rows()["Sara {$today}"]);
        $this->assertEquals(3, $this->project->fresh()->ownHours());
        $this->assertLessThanOrEqual(6, (float) DB::table('work_item_allocations')->where('employee_id', $this->sara->id)->whereDate('work_date', $today)->sum('hours'));

        $this->actingAs($this->betaOwner)->patchJson("/api/agency/projects/{$this->project->id}", ['estimated_hours' => 8])->assertOk();
        $this->assertEquals(3, $this->rows()["Sara {$today}"]);
        $this->assertEquals([8, 5], [$this->project->fresh()->scheduledHours(), $this->project->fresh()->ownHours()]);
        $this->assertSame($this->sara->id, $this->ticket->fresh()->helper_id);
        $this->assertSame($today, $this->ticket->fresh()->start_date->toDateString());
        // It cannot shrink below what the helper holds.
        $this->actingAs($this->betaOwner)->patchJson("/api/agency/projects/{$this->project->id}", ['estimated_hours' => 2])->assertStatus(422);
    }

    public function test_the_helpers_own_agency_wins_over_a_loan_nobody_started(): void
    {
        $today = $this->today->toDateString();
        $scheduler = app(WorkItemScheduler::class);
        $this->lend()->assertCreated();

        // Her own agency still sees and books the 3 h; lending and her own manager's view count them.
        $this->assertSame('3.00', $scheduler->dailyAvailability($this->sara, $this->today, $this->today)[0]['booked_hours']);
        $this->assertSame('6.00', $scheduler->holdingLoans()->dailyAvailability($this->sara, $this->today, $this->today)[0]['booked_hours']);
        $this->assertNotNull($scheduler->plan($this->sara, $this->today, $this->today, 300));
        $own = WorkItem::query()->where('employee_id', $this->sara->id)->firstOrFail();
        $own->allocations()->whereDate('work_date', $today)->update(['hours' => 6]);

        $this->artisan('manager:remind loans')->assertSuccessful();
        $this->artisan('manager:remind loans')->assertSuccessful();
        $told = DB::table('notifications')->where('notifiable_id', $this->manager->id)->where('data', 'like', '%needs moving%')->count();
        $this->assertSame(1, $told);
        $loan = collect($this->actingAs($this->manager)->getJson("/api/manager/projects?employee={$this->bilal->id}")->json('projects.0.tickets'))->firstWhere('id', $this->ticket->id)['loan'];
        $this->assertSame([$today], $loan['conflicts']);

        // The manager moves it to someone else who has the time, in one step.
        $max = $this->makeEmployee('Max');
        [$gamma, $gammaOwner] = $this->agency('Gamma');
        $this->hold($max, $gamma, $gammaOwner);
        $this->lend(helper: $this->sara)->assertStatus(422)->assertJsonValidationErrors('helper_id');
        $this->lend(helper: $max)->assertCreated();

        $this->assertEquals(["Bilal {$today}" => 3, "Max {$today}" => 3], $this->rows());
        $this->assertSame($max->id, $this->ticket->fresh()->helper_id);
        $this->assertSame(1, TicketLoan::query()->whereNull('ended_at')->count());
        $this->assertSame([], $this->mine($this->sara));
    }

    public function test_a_started_loan_holds_its_hours(): void
    {
        $this->lend()->assertCreated();
        $this->actingAs($this->sara)->postJson("/api/tickets/{$this->ticket->id}/transitions", ['action' => 'start'])->assertOk();

        $this->assertNull(app(WorkItemScheduler::class)->plan($this->sara, $this->today, $this->today, 100));
    }

    public function test_who_may_lend_and_to_whom(): void
    {
        $stranger = $this->makeEmployee('Zed');
        $other = $this->makeEmployee('Other manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);

        $this->lend(helper: $stranger)->assertStatus(422)->assertJsonValidationErrors('helper_id');
        $this->lend(helper: $this->bilal)->assertStatus(422)->assertJsonValidationErrors('helper_id');
        $this->actingAs($other)->getJson("/api/manager/tickets/{$this->ticket->id}/helpers")->assertNotFound();
        $this->actingAs($this->sara)->getJson("/api/manager/tickets/{$this->ticket->id}/helpers")->assertNotFound();
        $this->lend()->assertCreated();
        $this->lend()->assertStatus(422);
        // Sara's day is full now.
        $this->actingAs($this->manager)->postJson("/api/manager/tickets/{$this->kept->id}/loan", ['helper_id' => $this->sara->id, 'reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('reason');
    }
}
