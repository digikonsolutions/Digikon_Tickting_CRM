<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

class AdminTicketOverviewTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    /** @var array<string, Ticket> */
    private array $t = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFixture();
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();

        $wanted = [
            'late_urgent' => ['priority' => 'urgent', 'status' => 'in_progress', 'due_date' => $today->subDays(2)->toDateString()],
            'late_high' => ['priority' => 'high', 'status' => 'blocked', 'due_date' => $today->subDay()->toDateString()],
            'soon_normal' => ['priority' => 'normal', 'status' => 'todo', 'due_date' => $today->addDays(3)->toDateString()],
            'waiting_low' => ['priority' => 'low', 'status' => 'in_review', 'due_date' => $today->addDays(20)->toDateString()],
            'done_urgent' => ['priority' => 'urgent', 'status' => 'done', 'due_date' => $today->subDays(5)->toDateString()],
        ];
        // Create them all first: each new ticket replans the project and moves the others' dates.
        foreach (array_keys($wanted) as $name) {
            $this->t[$name] = $this->makeTicket('other', ucfirst($name), 1);
        }
        foreach ($wanted as $name => $attributes) {
            Ticket::whereKey($this->t[$name]->id)->update($attributes);
            $this->t[$name] = $this->t[$name]->fresh();
        }
    }

    public function test_summary_counts_what_is_happening_now(): void
    {
        $response = $this->actingAs($this->u['admin'])->getJson('/api/admin/tickets/summary')->assertOk();

        $response->assertJsonPath('totals.all', 5)
            ->assertJsonPath('totals.open', 4)
            ->assertJsonPath('totals.overdue', 2) // the done one is late but no longer counts
            ->assertJsonPath('totals.due_this_week', 1)
            ->assertJsonPath('totals.blocked', 1)
            ->assertJsonPath('totals.waiting_on_client', 1)
            ->assertJsonPath('totals.in_progress', 1)
            ->assertJsonPath('totals.unassigned', 0)
            ->assertJsonPath('totals.done_this_week', 1);

        $priorities = collect($response->json('by_priority'))->keyBy('priority');
        $this->assertSame(['open' => 1, 'overdue' => 1], array_intersect_key($priorities['urgent'], ['open' => 0, 'overdue' => 0]));
        $this->assertSame(1, $priorities['high']['overdue']);
        $this->assertSame(1, $priorities['normal']['open']);
        $this->assertSame(1, $priorities['low']['open']);

        $assignees = $response->json('by_assignee');
        $this->assertCount(1, $assignees);
        $this->assertSame($this->u['employee']->id, $assignees[0]['user']['id']);
        $this->assertSame(4, $assignees[0]['open']);
        $this->assertSame(2, $assignees[0]['overdue']);
        $this->assertSame(2, $assignees[0]['high_priority']);
        $this->assertSame(1, $assignees[0]['blocked']);
    }

    public function test_summary_respects_scope_filters_but_keeps_every_bucket(): void
    {
        $other = $this->outsider();
        $this->actingAs($this->u['admin'])->getJson('/api/admin/tickets/summary?agency_id='.$other->agency_id)
            ->assertOk()->assertJsonPath('totals.all', 0)->assertJsonCount(4, 'by_priority');

        // A status filter narrows the list, not the cards.
        $this->actingAs($this->u['admin'])->getJson('/api/admin/tickets/summary?status=blocked')
            ->assertOk()->assertJsonPath('totals.open', 4);
    }

    public function test_list_filters_by_priority_and_overdue_and_shows_assignee(): void
    {
        $keys = fn (string $query) => collect($this->actingAs($this->u['admin'])->getJson('/api/admin/tickets?'.$query)->assertOk()->json('tickets'))->pluck('key')->sort()->values()->all();

        $this->assertSame(collect([$this->t['late_urgent']->key, $this->t['done_urgent']->key])->sort()->values()->all(), $keys('priority=urgent'));
        $this->assertSame(collect([$this->t['late_urgent']->key, $this->t['late_high']->key])->sort()->values()->all(), $keys('overdue=1'));

        $row = collect($this->getJson('/api/admin/tickets?overdue=1')->json('tickets'))->firstWhere('key', $this->t['late_high']->key);
        $this->assertTrue($row['is_overdue']);
        $this->assertSame($this->u['employee']->name, $row['assignee']['name']);
        $this->getJson('/api/admin/tickets?priority=critical')->assertUnprocessable();
    }

    public function test_report_export_is_a_csv_of_the_tickets_in_view(): void
    {
        $response = $this->actingAs($this->u['admin'])->get('/api/admin/tickets/export?overdue=1');

        $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=tickets-report-', $response->headers->get('Content-Disposition'));
        $lines = array_values(array_filter(explode("\n", trim($response->streamedContent()))));
        $this->assertStringStartsWith('Key,Title,Agency,Manager,Project,"Assigned to",Priority,Status,Overdue', $lines[0]);
        $this->assertCount(3, $lines); // header + the two overdue tickets
        $this->assertStringContainsString($this->t['late_urgent']->key, $lines[1]);
        $this->assertStringContainsString($this->u['employee']->name, $lines[1]);
        $this->assertStringContainsString(',yes,', $lines[1]);
    }

    public function test_export_neutralises_spreadsheet_formulas(): void
    {
        Ticket::whereKey($this->t['soon_normal']->id)->update(['title' => '=HYPERLINK("http://evil")']);

        $csv = $this->actingAs($this->u['admin'])->get('/api/admin/tickets/export')->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_period_filter_recent_sort_and_created_and_completed_dates(): void
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        Ticket::whereKey($this->t['late_urgent']->id)->update(['created_at' => $now->subMinutes(5)]);
        Ticket::whereKey($this->t['late_high']->id)->update(['created_at' => $now->startOfWeek()->addMinute()]);
        foreach (['soon_normal', 'waiting_low', 'done_urgent'] as $old) {
            Ticket::whereKey($this->t[$old]->id)->update(['created_at' => $now->startOfWeek()->subDays(3)]);
        }
        $this->actingAs($this->u['admin']);
        $keys = fn (string $query) => collect($this->getJson('/api/admin/tickets?'.$query)->assertOk()->json('tickets'))->pluck('key')->all();

        $this->assertSame([$this->t['late_urgent']->key], $keys('period=today'));
        // This week (from Monday) includes today's ticket; a ticket made just after Monday 00:00 too, unless today is Monday and it is later.
        $this->assertContains($this->t['late_urgent']->key, $keys('period=week'));
        $this->assertContains($this->t['late_high']->key, $keys('period=week'));
        $this->assertNotContains($this->t['soon_normal']->key, $keys('period=week'));
        // To do comes first; within the in-progress tickets the newest leads.
        $recent = collect($this->getJson('/api/admin/tickets?sort=recent')->json('tickets'));
        $this->assertSame('todo', $recent->first()['status']);
        $this->assertSame($this->t['late_urgent']->key, $recent->firstWhere('status', 'in_progress')['key'], 'newest first within a status');
        $this->getJson('/api/admin/tickets?period=year')->assertUnprocessable();

        $rows = collect($this->getJson('/api/admin/tickets?sort=recent')->json('tickets'))->keyBy('key');
        $this->assertNotNull($rows[$this->t['late_urgent']->key]['created_at']);
        $this->assertNull($rows[$this->t['late_urgent']->key]['completed_at']);
        $this->assertNotNull($rows[$this->t['done_urgent']->key]['completed_at']);

        $this->getJson('/api/admin/tickets/summary?period=today')->assertOk()
            ->assertJsonPath('totals.all', 5) // the period narrows the list, not the cards
            ->assertJsonPath('totals.created_today', 1);
        $csv = $this->get('/api/admin/tickets/export?period=today')->streamedContent();
        $this->assertStringContainsString(',Completed', explode("\n", $csv)[0]);
        $this->assertCount(2, array_filter(explode("\n", trim($csv))));
    }

    public function test_search_matches_the_assigned_employee_by_name(): void
    {
        $helper = User::factory()->create(['role' => Role::Employee, 'name' => 'Zainab Helper']);
        Ticket::whereKey($this->t['soon_normal']->id)->update(['helper_id' => $helper->id]);
        $this->actingAs($this->u['admin']);
        $keys = fn (string $search) => collect($this->getJson('/api/admin/tickets?search='.urlencode($search))->assertOk()->json('tickets'))->pluck('key')->all();

        $this->assertSame([$this->t['soon_normal']->key], $keys('zainab'));
        // The project's employee matches their own tickets, but not the one lent to someone else.
        $own = $keys(substr($this->u['employee']->name, 0, 6));
        $this->assertCount(4, $own);
        $this->assertNotContains($this->t['soon_normal']->key, $own);
    }

    public function test_to_do_comes_first_done_last_and_a_date_range_filters_by_created_day(): void
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        Ticket::whereKey($this->t['done_urgent']->id)->update(['created_at' => $now]);
        Ticket::whereKey($this->t['soon_normal']->id)->update(['created_at' => $now->subDays(30)]);
        $this->actingAs($this->u['admin']);

        $statuses = collect($this->getJson('/api/admin/tickets?sort=recent')->json('tickets'))->pluck('status')->all();
        $this->assertSame('todo', $statuses[0]);
        $this->assertSame('done', end($statuses));

        $day = $now->subDays(30)->toDateString();
        $keys = collect($this->getJson("/api/admin/tickets?created_from={$day}&created_to={$day}")->assertOk()->json('tickets'))->pluck('key')->all();
        $this->assertSame([$this->t['soon_normal']->key], $keys);
        $this->getJson("/api/admin/tickets?created_from={$now->toDateString()}&created_to={$day}")->assertUnprocessable();
        $this->assertCount(2, array_filter(explode("\n", trim($this->get("/api/admin/tickets/export?created_from={$day}&created_to={$day}")->streamedContent()))));
    }

    public function test_agency_manager_is_shown_and_filterable(): void
    {
        $manager = User::factory()->create(['role' => Role::Admin, 'name' => 'Mona Manager']);
        $this->agency->profile()->updateOrCreate([], ['account_manager_id' => $manager->id]);
        $other = User::factory()->create(['role' => Role::Admin]);
        $this->actingAs($this->u['admin']);

        $row = $this->getJson('/api/admin/tickets')->assertOk()->json('tickets.0');
        $this->assertSame(['id' => $manager->id, 'name' => 'Mona Manager'], $row['manager']);
        $this->getJson('/api/admin/tickets?manager_id='.$manager->id)->assertJsonPath('pagination.total', 5);
        $this->getJson('/api/admin/tickets?manager_id='.$other->id)->assertJsonPath('pagination.total', 0);
        $this->assertStringContainsString('Mona Manager', $this->get('/api/admin/tickets/export')->streamedContent());
    }

    public function test_people_are_capped_in_the_summary_and_paged_with_search(): void
    {
        // Give eight more employees one open ticket each, through lent (helper) tickets.
        $extra = User::factory()->count(9)->create(['role' => Role::Employee]);
        foreach ($extra as $index => $employee) {
            $ticket = $this->makeTicket('other', 'Extra '.$index, 1);
            Ticket::whereKey($ticket->id)->update(['helper_id' => $employee->id, 'status' => 'todo']);
        }
        $this->actingAs($this->u['admin']);

        $summary = $this->getJson('/api/admin/tickets/summary')->assertOk();
        $summary->assertJsonCount(8, 'by_assignee')->assertJsonPath('assignee_total', 10);
        $this->assertSame($this->u['employee']->id, $summary->json('by_assignee.0.user.id'), 'busiest first');

        $page = $this->getJson('/api/admin/tickets/assignees')->assertOk();
        $page->assertJsonPath('pagination.total', 10)->assertJsonCount(10, 'people');
        $name = $extra[3]->name;
        $this->getJson('/api/admin/tickets/assignees?name='.urlencode($name))->assertOk()
            ->assertJsonPath('people.0.user.name', $name);
        $this->actingAs($this->u['owner'])->getJson('/api/admin/tickets/assignees')->assertForbidden();
    }

    public function test_only_admins_can_see_the_overview(): void
    {
        foreach (['owner', 'client', 'employee'] as $who) {
            $this->actingAs($this->u[$who])->getJson('/api/admin/tickets/summary')->assertForbidden();
            $this->actingAs($this->u[$who])->get('/api/admin/tickets/export', ['Accept' => 'application/json'])->assertForbidden();
        }
        $lead = User::factory()->create(['role' => Role::TeamLead]);
        $this->actingAs($lead)->getJson('/api/admin/tickets/summary')->assertForbidden();
    }
}
