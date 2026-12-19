<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\WorkItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** GET /api/agency/tickets: every ticket of the owner's agency (or a client's own projects) with filters. */
class AgencyTicketsListTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private function ticket(WorkItem $project, string $title, string $status = 'todo', string $priority = 'normal'): Ticket
    {
        $ticket = Ticket::create(['work_item_id' => $project->id, 'agency_id' => $project->agency_id, 'title' => $title, 'description' => 'd', 'estimated_hours' => 1, 'position' => 0, 'priority' => $priority]);
        $ticket->forceFill(['status' => $status])->save();

        return $ticket;
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\User, 2: \App\Models\User, 3: WorkItem, 4: WorkItem} */
    private function world(): array
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $ann = $this->makeClient($agency, 'Ann');
        $bob = $this->makeClient($agency, 'Bob');
        $emp = $this->makeEmployee('Emp');
        $annProject = $this->book($this->hold($emp, $agency, $ann), 'in_progress', [[$this->today->addDays(2), 2]], null, 'Ann site');
        $bobProject = $this->book($this->hold($this->makeEmployee('Emp2'), $agency, $bob), 'in_progress', [[$this->today->addDays(2), 2]], null, 'Bob site');

        return [$owner, $ann, $bob, $annProject, $bobProject];
    }

    public function test_the_owner_sees_every_ticket_of_the_agency_and_filters_them(): void
    {
        [$owner, $ann, , $annProject, $bobProject] = $this->world();
        $this->ticket($annProject, 'Fix header', 'in_progress', 'high');
        $this->ticket($annProject, 'Review copy', 'in_review');
        $this->ticket($bobProject, 'Bob form', 'waiting_on_client');
        $this->ticket($bobProject, 'Old', 'cancelled');

        $all = $this->actingAs($owner)->getJson('/api/agency/tickets')->assertOk();
        $this->assertSame(4, $all->json('pagination.total'));
        $this->assertSame('Ann site', collect($all->json('tickets'))->firstWhere('title', 'Fix header')['project_title']);
        $this->assertSame('Ann', collect($all->json('tickets'))->firstWhere('title', 'Fix header')['client_name']);

        $this->getJson('/api/agency/tickets?status=in_review')->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.title', 'Review copy');
        $this->getJson('/api/agency/tickets?waiting=you')->assertJsonCount(2, 'tickets');
        $this->getJson('/api/agency/tickets?priority=high')->assertJsonCount(1, 'tickets');
        $this->getJson("/api/agency/tickets?project_id={$bobProject->id}")->assertJsonCount(2, 'tickets');
        $this->getJson("/api/agency/tickets?client_id={$ann->id}")->assertJsonCount(2, 'tickets');
        $this->getJson('/api/agency/tickets?search=header')->assertJsonCount(1, 'tickets');
        $this->getJson('/api/agency/tickets?search=%25')->assertJsonCount(0, 'tickets');
        $this->getJson('/api/agency/tickets?per_page=3&page=2')->assertJsonCount(1, 'tickets')->assertJsonPath('pagination.last_page', 2);
        $this->getJson('/api/agency/tickets?status=nonsense')->assertUnprocessable();
    }

    public function test_search_finds_a_ticket_by_its_key(): void
    {
        [$owner, , , $annProject] = $this->world();
        $annProject->agency->update(['ticket_prefix' => 'NWD']);          // before any ticket exists: the prefix is immutable afterwards
        $this->ticket($annProject, 'Fix header')->forceFill(['number' => 7])->save();

        $this->actingAs($owner)->getJson('/api/agency/tickets?search=NWD-7')->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.title', 'Fix header');
    }

    public function test_a_client_only_sees_tickets_on_their_own_projects(): void
    {
        [, $ann, $bob, $annProject, $bobProject] = $this->world();
        $this->ticket($annProject, 'Ann ticket');
        $this->ticket($bobProject, 'Bob ticket');

        $this->actingAs($ann)->getJson('/api/agency/tickets')->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.title', 'Ann ticket');
        $this->getJson("/api/agency/tickets?project_id={$bobProject->id}")->assertJsonCount(0, 'tickets');
        $this->actingAs($bob)->getJson('/api/agency/tickets?client_id='.$ann->id)->assertJsonPath('tickets.0.title', 'Bob ticket');   // client_id is ignored for clients
    }

    public function test_the_list_downloads_as_a_csv_with_the_same_filters_and_scope(): void
    {
        [$owner, $ann, , $annProject, $bobProject] = $this->world();
        $this->ticket($annProject, 'Fix header', 'in_progress', 'high');
        $this->ticket($annProject, '=SUM(A1)', 'todo');
        $this->ticket($bobProject, 'Bob form', 'waiting_on_client');

        $csv = $this->actingAs($owner)->get('/api/agency/tickets/export?priority=high')->assertOk()->streamedContent();
        $this->assertStringContainsString('Ticket,Title,Project,Client,"Assigned to"', $csv);
        $this->assertStringContainsString('"Fix header","Ann site",Ann,Emp,"In progress",High', $csv);
        $this->assertStringNotContainsString('Bob form', $csv);

        $all = $this->get('/api/agency/tickets/export')->streamedContent();
        $this->assertStringContainsString("'=SUM(A1)", $all, 'a cell that looks like a formula is not run by Excel');
        $this->assertStringContainsString('Bob form', $all);

        // A client downloads only the tickets on their own projects.
        $mine = $this->actingAs($ann)->get('/api/agency/tickets/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Fix header', $mine);
        $this->assertStringNotContainsString('Bob form', $mine);
        $this->actingAs($this->makeEmployee('Staff'))->get('/api/agency/tickets/export')->assertForbidden();
    }

    private function age(Ticket $ticket, int $days): void
    {
        Ticket::query()->whereKey($ticket->id)->update(['updated_at' => now()->subDays($days)]);
    }

    public function test_each_ticket_has_a_schedule_that_filters_counts_and_exports_the_same_way(): void
    {
        [$owner, , , $annProject, $bobProject] = $this->world();
        $late = $this->ticket($annProject, 'Late one', 'in_progress');
        $late->forceFill(['due_date' => $this->today->subDays(3)->toDateString()])->save();
        $stuck = $this->ticket($annProject, 'Stuck one', 'in_progress');
        $this->age($stuck, 9);
        $quiet = $this->ticket($annProject, 'Quiet but logging', 'in_progress');
        $this->age($quiet, 9);
        TimeEntry::create(['ticket_id' => $quiet->id, 'work_item_id' => $annProject->id, 'user_id' => $annProject->employee_id, 'entry_date' => $this->today->toDateString(), 'minutes' => 30, 'source' => 'manual']);
        $soon = $this->ticket($bobProject, 'Due soon, not started', 'todo');
        $soon->forceFill(['due_date' => $this->today->addDay()->toDateString()])->save();
        $hours = $this->ticket($bobProject, 'Nearly out of hours', 'in_progress');   // estimated 1 h
        TimeEntry::create(['ticket_id' => $hours->id, 'work_item_id' => $bobProject->id, 'user_id' => $bobProject->employee_id, 'entry_date' => $this->today->toDateString(), 'minutes' => 55, 'source' => 'manual']);
        $waiting = $this->ticket($bobProject, 'Waiting on you', 'in_review');
        $this->age($waiting, 4);
        $this->ticket($bobProject, 'Fine', 'todo');
        $this->ticket($bobProject, 'Done one', 'done');

        $list = $this->actingAs($owner)->getJson('/api/agency/tickets?per_page=50')->assertOk();
        $by = collect($list->json('tickets'))->keyBy('title');
        $this->assertSame(['late', 'past_due', 3], [$by['Late one']['health']['state'], $by['Late one']['health']['reason'], $by['Late one']['health']['days']]);
        $this->assertSame(['stuck', 9], [$by['Stuck one']['health']['state'], $by['Stuck one']['health']['days']]);
        $this->assertSame('on_track', $by['Quiet but logging']['health']['state'], 'time logged today means it is not stuck');
        $this->assertSame(['at_risk', 'due_soon_not_started'], [$by['Due soon, not started']['health']['state'], $by['Due soon, not started']['health']['reason']]);
        $this->assertSame(['at_risk', 'hours_nearly_used', 92], [$by['Nearly out of hours']['health']['state'], $by['Nearly out of hours']['health']['reason'], $by['Nearly out of hours']['health']['percent']]);
        $this->assertSame(['on_track', 'waiting_on_you', 4], [$by['Waiting on you']['health']['state'], $by['Waiting on you']['health']['reason'], $by['Waiting on you']['health']['days']]);
        $this->assertNull($by['Done one']['health']['state']);
        $this->assertSame('Emp', $by['Late one']['assignee']['name']);

        // The numbers, the filters and the rows agree.
        $summary = $list->json('summary');
        $this->assertSame(['total' => 8, 'open' => 7, 'waiting' => 1, 'late' => 1, 'stuck' => 1, 'at_risk' => 2, 'on_track' => 3, 'done' => 1],
            collect($summary)->only(['total', 'open', 'waiting', 'late', 'stuck', 'at_risk', 'on_track', 'done'])->all());
        $this->assertSame(1, $summary['waiting_overdue'], 'waiting 4 days is past the 2-day review target');
        $titles = fn (string $query): array => collect($this->getJson("/api/agency/tickets?per_page=50&{$query}")->assertOk()->json('tickets'))->pluck('title')->sort()->values()->all();
        $this->assertSame(['Late one'], $titles('health=late'));
        $this->assertSame(['Stuck one'], $titles('health=stuck'));
        $this->assertSame(['Due soon, not started', 'Nearly out of hours'], $titles('health=at_risk'));
        $this->assertSame(['Due soon, not started', 'Late one', 'Nearly out of hours', 'Stuck one'], $titles('health=attention'));
        $this->assertSame(['Fine', 'Quiet but logging', 'Waiting on you'], $titles('health=on_track'));
        $this->assertCount(7, $titles('status=open'));
        $this->assertSame(['Late one'], $titles('deadline=overdue'));
        $this->assertSame(['Due soon, not started'], $titles('deadline=this_week'));
        $this->assertSame(['Due soon, not started'], $titles('due_from='.$this->today->toDateString().'&due_to='.$this->today->addDays(2)->toDateString()));
        $this->assertCount(8, $titles('created_from='.$this->today->subDay()->toDateString()));
        $this->assertCount(0, $titles('created_to='.$this->today->subDays(2)->toDateString()));
        $this->assertCount(3, $titles('employee_id='.$annProject->employee_id));
        $this->assertSame(['Late one', 'Due soon, not started'], array_slice(array_column($this->getJson('/api/agency/tickets?sort=due&status=open')->json('tickets'), 'title'), 0, 2));
        $this->getJson('/api/agency/tickets?health=sideways')->assertUnprocessable();

        // The options for the filters come with the list: no second request.
        $options = $list->json('filter_options');
        $this->assertSame(['Ann site', 'Bob site'], array_column($options['projects'], 'title'));
        $this->assertSame(['Ann', 'Bob'], array_column($options['clients'], 'name'));
        $this->assertSame(3, collect($options['employees'])->firstWhere('id', $annProject->employee_id)['open']);

        // The download shows the same schedule, and JSON feeds the printable report.
        $csv = $this->get('/api/agency/tickets/export?health=attention')->assertOk()->streamedContent();
        $this->assertStringContainsString('Schedule', $csv);
        $this->assertStringContainsString('Stuck one', $csv);
        $this->assertStringContainsString(',Late,', $csv);
        $this->assertStringNotContainsString('Fine', $csv);
        $json = $this->getJson('/api/agency/tickets/export?format=json&project_id='.$annProject->id)->assertOk();
        $this->assertSame(['Late one', 'Quiet but logging', 'Stuck one'], collect($json->json('tickets'))->pluck('title')->sort()->values()->all());
        $this->assertSame('Ann site', $json->json('names.project'));
        $row = collect($json->json('tickets'))->firstWhere('title', 'Stuck one');
        $this->assertSame(['stuck', 9], [$row['health'], $row['health_days']]);
        $this->assertArrayHasKey('agency', $json->json());
    }

    public function test_a_client_is_told_only_what_is_late_and_cannot_filter_by_the_agencys_own_view(): void
    {
        [, $ann, , $annProject] = $this->world();
        $stuck = $this->ticket($annProject, 'Stuck one', 'in_progress');
        $this->age($stuck, 9);
        $late = $this->ticket($annProject, 'Late one', 'todo');
        $late->forceFill(['due_date' => $this->today->subDay()->toDateString()])->save();

        $json = $this->actingAs($ann)->getJson('/api/agency/tickets')->assertOk();
        $by = collect($json->json('tickets'))->keyBy('title');
        $this->assertSame('on_track', $by['Stuck one']['health']['state'], 'stuck is the agency\'s own business');
        $this->assertSame('late', $by['Late one']['health']['state']);
        $this->assertNull($by['Late one']['assignee'], 'who does the work is the agency\'s own business');
        $this->assertSame(0, $json->json('summary.stuck'));
        $this->assertSame(0, $json->json('summary.waiting_overdue'));
        $this->assertSame([], $json->json('filter_options.clients'));
        $this->assertSame([], $json->json('filter_options.employees'));
        $this->getJson('/api/agency/tickets?health=stuck')->assertUnprocessable();
        $this->getJson('/api/agency/tickets?employee_id=1')->assertUnprocessable();
    }


    public function test_other_agencies_never_leak_and_other_roles_are_refused(): void
    {
        [$owner, , , $annProject] = $this->world();
        $this->ticket($annProject, 'Ours');
        $rival = $this->makeAgency('Rival');
        $rivalOwner = $this->makeOwner($rival, 'Rival Owner');
        $rivalProject = $this->book($this->hold($this->makeEmployee('Zed'), $rival, $this->makeClient($rival, 'RC')), 'in_progress', [[$this->today->addDays(3), 2]], null, 'Secret project');
        $this->ticket($rivalProject, 'Secret ticket');

        $json = $this->actingAs($owner)->getJson('/api/agency/tickets')->assertOk();
        $this->assertSame(['Ours'], array_column($json->json('tickets'), 'title'));
        $this->getJson("/api/agency/tickets?project_id={$rivalProject->id}")->assertJsonCount(0, 'tickets');
        $this->assertStringNotContainsString('Secret', $json->getContent());
        $this->actingAs($rivalOwner)->getJson('/api/agency/tickets')->assertJsonPath('tickets.0.title', 'Secret ticket');

        $this->actingAs($this->makeEmployee('Staff'))->getJson('/api/agency/tickets')->assertForbidden();
        auth()->forgetGuards();
        $this->getJson('/api/agency/tickets')->assertUnauthorized();
    }
}
