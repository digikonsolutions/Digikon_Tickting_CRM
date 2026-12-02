<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AgencyContract;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The agency health list: reasons counted by plain rules, serious ones first, admins only. */
class AgencyHealthTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
    }

    public function test_agencies_with_nothing_wrong_are_left_out_and_each_reason_is_counted(): void
    {
        $calm = Agency::create(['name' => 'Calm Co']);
        $busy = Agency::create(['name' => 'Busy Co']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $busy->id, 'is_active' => true]);
        AgencyContract::create(['agency_id' => $busy->id, 'plan_name' => 'Growth', 'status' => 'active', 'hours_per_month' => 60, 'start_date' => '2026-11-01', 'end_date' => '2026-12-14']);
        foreach (range(1, 3) as $n) {
            $this->project($busy, $owner, '2026-12-01');
        }
        Ticket::forceCreate(['agency_id' => $busy->id, 'created_by' => $owner->id, 'submitted_by_id' => $owner->id, 'number' => 1, 'ref' => 'BUSY-1', 'title' => 'Down', 'description' => 'x', 'priority' => 'urgent', 'status' => 'new', 'type' => 'technical_support', 'kind' => 'support']);
        DB::table('agency_requests')->insert(['agency_id' => $busy->id, 'user_id' => $owner->id, 'type' => 'more_hours', 'message' => 'x', 'status' => 'open', 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);

        $rows = app(\App\Services\AgencyHealth::class)->all();

        $this->assertSame(['Busy Co'], array_column($rows, 'name'));
        $this->assertNotContains('Calm Co', array_column($rows, 'name'));
        $this->assertSame('attention', $rows[0]['level']);
        $texts = array_column($rows[0]['signals'], 'text', 'key');
        $this->assertSame('The contract ends in 5 days.', $texts['contract_ending']);
        $this->assertSame('3 projects are overdue.', $texts['overdue']);
        $this->assertSame('1 critical support ticket is open.', $texts['critical']);
        $this->assertSame('1 request has waited more than two days.', $texts['requests']);
        $this->assertNotNull($calm);
    }

    public function test_a_mild_reason_alone_means_watch_and_serious_agencies_come_first(): void
    {
        $watch = Agency::create(['name' => 'Aardvark Watch']);
        $serious = Agency::create(['name' => 'Zebra Serious']);
        $w = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $watch->id, 'is_active' => true]);
        $s = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $serious->id, 'is_active' => true]);
        $this->project($watch, $w, '2026-12-01');
        foreach (range(1, 4) as $n) {
            $this->project($serious, $s, '2026-12-02');
        }

        $rows = app(\App\Services\AgencyHealth::class)->all();

        $this->assertSame([['Zebra Serious', 'attention'], ['Aardvark Watch', 'watch']], array_map(fn (array $r): array => [$r['name'], $r['level']], $rows));
        $this->assertSame('1 project is overdue.', $rows[1]['signals'][0]['text']);
    }

    public function test_suspended_agencies_are_not_listed_and_the_endpoint_is_for_admins_only(): void
    {
        $gone = Agency::create(['name' => 'Gone Co', 'status' => 'suspended']);
        $g = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $gone->id, 'is_active' => true]);
        $this->project($gone, $g, '2026-12-01');
        $live = Agency::create(['name' => 'Live Co']);
        $l = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $live->id, 'is_active' => true]);
        $this->project($live, $l, '2026-12-01');

        $this->getJson('/api/admin/agency-health')->assertUnauthorized();
        $this->actingAs($l)->getJson('/api/admin/agency-health')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/admin/agency-health')->assertOk()->assertJsonPath('counts', ['attention' => 0, 'watch' => 1])->assertJsonPath('agencies.0.name', 'Live Co');
    }

    private function project(Agency $agency, User $owner, string $due): WorkItem
    {
        $this->number++;
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $owner->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);
        $project = WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $owner->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => "Site {$this->number}", 'description' => 'Work.', 'estimated_hours' => 20, 'start_date' => '2026-11-23', 'due_date' => $due, 'status' => 'in_progress',
        ]);
        // Recent ticket activity, so only the tests about quiet projects see a quiet one.
        Ticket::create(['agency_id' => $agency->id, 'work_item_id' => $project->id, 'created_by' => $owner->id, 'number' => 100 + $this->number, 'title' => 'T', 'description' => 'x', 'estimated_hours' => 1, 'position' => 1, 'status' => 'todo']);

        return $project;
    }
}
