<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** The owner's Projects list: filters by client, employee and deadline, sorting, and the counts behind the KPIs. */
class AgencyProjectFiltersTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    public function test_projects_can_be_filtered_sorted_and_counted(): void
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $dan = $this->makeClient($agency, 'Dan Client');
        $ann = $this->hold($this->makeEmployee('Ann'), $agency, $cara);
        $bob = $this->hold($this->makeEmployee('Bob'), $agency, $dan);
        $this->book($ann, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDay(), 'Late site');
        $this->book($ann, 'scheduled', [[$this->today->addDay(), 2]], $this->today->addDays(3), 'Soon app');
        $this->book($bob, 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(20), 'Later shop');
        $this->book($bob, 'completed', [[$this->today->subDays(10), 2]], $this->today->subDays(2), 'Done blog');
        $titles = fn (string $query): array => array_column($this->actingAs($owner)->getJson('/api/agency/projects?'.$query)->assertOk()->json('projects'), 'title');

        $this->assertSame(['Late site'], $titles('deadline=overdue'));
        $this->assertSame(['Soon app'], $titles('deadline=this_week'));
        $this->assertSame(['Later shop'], $titles('deadline=later'));
        $this->assertSame(['Done blog', 'Later shop'], $titles("client_id={$dan->id}&sort=newest"), 'newest first (same second: the later one)');
        $this->assertSame(['Done blog', 'Late site', 'Soon app', 'Later shop'], $titles('sort=due'));
        $this->assertSame(['Done blog', 'Late site', 'Later shop', 'Soon app'], $titles('sort=title'));
        $this->assertSame(['Soon app', 'Late site'], array_values(array_intersect(['Soon app', 'Late site'], $titles("employee_id={$ann->employee_id}"))));
        $this->assertCount(2, $titles("employee_id={$ann->employee_id}"));

        $json = $this->actingAs($owner)->getJson('/api/agency/projects')->json();
        $this->assertSame([3, 1, 1], [$json['summary']['active'], $json['summary']['overdue'], $json['summary']['due_this_week']]);
        $this->assertSame(['Cara Client', 'Dan Client'], array_column($json['filter_options']['clients'], 'name'));
        $this->assertSame(['Ann', 'Bob'], array_column($json['filter_options']['employees'], 'name'));

        // A client may not filter by another client, and gets no client list.
        $this->actingAs($cara)->getJson("/api/agency/projects?client_id={$dan->id}")->assertUnprocessable();
        $this->actingAs($cara)->getJson('/api/agency/projects')->assertOk()->assertJsonPath('filter_options.clients', []);
        $this->actingAs($owner)->getJson('/api/agency/projects?deadline=someday')->assertUnprocessable();
    }

    public function test_each_project_has_a_health_that_filters_counts_and_exports_the_same_way(): void
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $ann = $this->hold($this->makeEmployee('Ann'), $agency, $cara);
        $this->book($ann, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $this->book($ann, 'in_progress', [[$this->today->addDay(), 2], [$this->today->addDays(6), 2]], $this->today->addDays(4), 'Booked past due');
        $unbooked = $this->book($ann, 'scheduled', [[$this->today->subDays(3), 2]], $this->today->addDays(3), 'Nothing booked');
        \App\Models\Ticket::create(['work_item_id' => $unbooked->id, 'title' => 'Open work', 'description' => 'd', 'estimated_hours' => 2, 'position' => 0]);
        $this->book($ann, 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(10), 'Fine');
        $this->book($ann, 'completed', [[$this->today->subDays(9), 2]], $this->today->subDays(8), 'Delivered');
        $list = fn (string $query): array => $this->actingAs($owner)->getJson('/api/agency/projects?'.$query)->assertOk()->json();
        $titles = fn (string $query): array => array_column($list($query)['projects'], 'title');

        $rows = collect($list('per_page=50')['projects'])->keyBy('title');
        $this->assertSame(['late', 'past_due', 2], [$rows['Late site']['health']['state'], $rows['Late site']['health']['reason'], $rows['Late site']['health']['days']]);
        $this->assertSame(['at_risk', 'booked_past_due', 2], [$rows['Booked past due']['health']['state'], $rows['Booked past due']['health']['reason'], $rows['Booked past due']['health']['days']]);
        $this->assertSame(['at_risk', 'not_booked'], [$rows['Nothing booked']['health']['state'], $rows['Nothing booked']['health']['reason']]);
        $this->assertSame('on_track', $rows['Fine']['health']['state']);
        $this->assertNull($rows['Delivered']['health']['state']);

        // The filters use the same rules as the labels, and so do the counts.
        $this->assertSame(['Late site'], $titles('health=late'));
        $this->assertEqualsCanonicalizing(['Booked past due', 'Nothing booked'], $titles('health=at_risk'));
        $this->assertSame(['Fine'], $titles('health=on_track'));
        $this->assertEqualsCanonicalizing(['Late site', 'Booked past due', 'Nothing booked'], $titles('health=attention'));
        $summary = $list('')['summary'];
        $this->assertSame([1, 2, 1], [$summary['on_track'], $summary['at_risk'], $summary['late']]);
        $this->assertSame([['id' => $ann->employee_id, 'name' => 'Ann', 'open' => 4]], $list('')['filter_options']['employees']);
        $this->assertSame([], $titles('created_to='.$this->today->subDay()->toDateString()));

        // The download takes the same filters: CSV for Excel, JSON for the printable report.
        $csv = $this->actingAs($owner)->get('/api/agency/projects/export?health=late')->assertOk()->streamedContent();
        $this->assertStringContainsString('Project,Client,Assignee', $csv);
        $this->assertStringContainsString('Late site', $csv);
        $this->assertStringNotContainsString('Fine', $csv);
        $json = $this->actingAs($owner)->getJson('/api/agency/projects/export?format=json&health=attention')->assertOk()->json();
        $this->assertSame('Northwind', $json['agency']['name']);
        $this->assertCount(3, $json['projects']);
        $this->actingAs($owner)->getJson('/api/agency/projects?health=sometimes')->assertUnprocessable();
    }

    public function test_the_old_overdue_link_from_the_dashboard_still_means_late(): void
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $this->book($this->hold($this->makeEmployee('Ann'), $agency, $this->makeClient($agency, 'Cara')), 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $this->book($this->hold($this->makeEmployee('Bo'), $agency, $this->makeClient($agency, 'Dan')), 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(30), 'Fine site');

        $late = $this->actingAs($owner)->getJson('/api/agency/projects?health=overdue')->assertOk();
        $this->assertSame(['Late site'], array_column($late->json('projects'), 'title'));
    }
}