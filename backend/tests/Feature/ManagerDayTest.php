<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AttendanceHoliday;
use App\Models\AuditLog;
use App\Models\EmployeeLetterDetail;
use App\Models\LeaveRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Support\StaffCapability;
use App\Services\WorkItemScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

class ManagerDayTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $sara;

    private User $bilal;

    private Agency $alpha;

    private Agency $beta;

    private WorkItem $saraProject;

    private CarbonImmutable $date;

    protected function setUp(): void
    {
        parent::setUp();
        // A Wednesday morning, before the booking cut-off.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', config('app.timezone')));
        $this->setUpWeek();
        $this->date = $this->today;

        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->manager = $this->makeEmployee('Mona Manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);
        $this->sara = $this->makeEmployee('Sara');
        $this->bilal = $this->makeEmployee('Bilal');
        $this->alpha = $this->makeAgency('Alpha');
        $this->beta = $this->makeAgency('Beta');
        $this->manage($this->alpha, $this->manager);
        $this->manage($this->beta, $this->manager);
        $this->saraProject = $this->book($this->hold($this->sara, $this->alpha, $this->makeOwner($this->alpha)), 'scheduled', [[$this->date, 3]]);
        $this->book($this->hold($this->bilal, $this->beta, $this->makeOwner($this->beta, 'Other owner')), 'in_progress', [[$this->date, 6]]);
    }

    private function manage(Agency $agency, ?User $manager): void
    {
        $agency->profile()->updateOrCreate([], ['account_manager_id' => $manager?->id]);
    }

    /** @return array<string, mixed> */
    private function row(array $body, User $employee): array
    {
        return collect($body['people'])->firstWhere('employee.id', $employee->id);
    }

    private function ticket(WorkItem $project, float $hours): Ticket
    {
        $ticket = Ticket::create([
            'work_item_id' => $project->id, 'agency_id' => $project->agency_id, 'created_by' => $project->client_id,
            'title' => 'Landing page', 'description' => 'Build it.', 'estimated_hours' => $hours, 'priority' => 'normal', 'status' => 'todo', 'position' => 1,
        ]);
        DB::table('ticket_allocations')->insert(['ticket_id' => $ticket->id, 'work_date' => $this->date->toDateString(), 'hours' => $hours]);

        return $ticket;
    }

    private function leave(User $employee, bool $half = false): void
    {
        LeaveRequest::create([
            'user_id' => $employee->id, 'type' => 'sick', 'start_date' => $this->date->toDateString(), 'end_date' => $this->date->toDateString(),
            'half_day' => $half, 'days' => $half ? 0.5 : 1, 'reason' => 'Private reason', 'status' => 'approved',
        ]);
    }

    public function test_the_manager_sees_booked_given_free_and_worked_for_each_person(): void
    {
        $ticket = $this->ticket($this->saraProject, 2);
        DB::table('time_entries')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $this->saraProject->id, 'user_id' => $this->sara->id,
            'entry_date' => $this->date->toDateString(), 'minutes' => 90, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        $body = $this->actingAs($this->manager)->getJson('/api/manager/day')->assertOk()->json();

        $sara = $this->row($body, $this->sara);
        $this->assertEquals([6, 3, 2, 1, 3, 1.5], [$sara['day'], $sara['booked'], $sara['given'], $sara['without_ticket'], $sara['free'], $sara['worked']]);
        $this->assertSame('room', $sara['state']);
        $this->assertSame('Landing page', $sara['tickets'][0]['title']);
        $this->assertSame('no_tickets', $this->row($body, $this->bilal)['state']);
        $this->assertEquals([12, 9, 3, 2], [$body['totals']['day'], $body['totals']['booked'], $body['totals']['free'], $body['totals']['short']]);
    }

    public function test_a_manager_never_sees_another_managers_agency(): void
    {
        $other = $this->makeEmployee('Other manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);
        $this->manage($this->beta, $other);

        $mine = $this->actingAs($this->manager)->getJson('/api/manager/day')->assertOk()->json();
        $theirs = $this->actingAs($other)->getJson('/api/manager/day')->assertOk()->json();

        $this->assertSame(['Sara'], array_column(array_column($mine['people'], 'employee'), 'name'));
        $this->assertSame(['Bilal'], array_column(array_column($theirs['people'], 'employee'), 'name'));
    }

    public function test_only_people_with_the_permission_and_admins_have_a_manager_screen(): void
    {
        $this->actingAs($this->sara)->getJson('/api/manager/day')->assertNotFound();
        $this->actingAs($this->admin)->getJson('/api/manager/day')->assertOk()->assertJsonPath('totals.people', 0);
        $this->actingAs($this->makeOwner($this->makeAgency('Gamma'), 'Gamma owner'))->getJson('/api/manager/day')->assertForbidden();
        $this->actingAs($this->manager)->getJson('/api/admin/managers/day')->assertForbidden();
    }

    public function test_leave_and_holidays_leave_no_free_hours_and_never_say_why(): void
    {
        $this->leave($this->sara);
        $response = $this->actingAs($this->manager)->getJson('/api/manager/day')->assertOk();
        $sara = $this->row($response->json(), $this->sara);
        $this->assertEquals([0, 0, 3], [$sara['day'], $sara['free'], $sara['over']]);
        $this->assertSame(['clash', 'leave'], [$sara['state'], $sara['away']]);
        $this->assertStringNotContainsString('Private reason', $response->getContent());
        $this->assertStringNotContainsString('sick', $response->getContent());

        AttendanceHoliday::create(['date' => $this->date->toDateString(), 'name' => 'Day off']);
        $bilal = $this->row($this->actingAs($this->manager)->getJson('/api/manager/day')->json(), $this->bilal);
        $this->assertEquals([0, 0], [$bilal['day'], $bilal['free']]);
    }

    public function test_the_scheduler_books_nothing_new_onto_leave(): void
    {
        $scheduler = app(WorkItemScheduler::class);
        $this->assertSame(300, $scheduler->availableUnits($this->sara, $this->date, $this->date));

        $this->leave($this->sara, true);
        $this->assertSame(0, $scheduler->availableUnits($this->sara, $this->date, $this->date));
        $this->assertSame(300, $scheduler->availableUnits($this->sara, $this->date->addDay(), $this->date->addDay()) - 300);

        $this->leave($this->sara, true);
        $day = $scheduler->dailyAvailability($this->sara, $this->date, $this->date)[0];
        $this->assertSame(['0.00', 'unavailable'], [$day['available_hours'], $day['reason']]);
        $this->assertNull($scheduler->plan($this->sara, $this->date, $this->date, 100));
    }

    public function test_the_week_runs_monday_to_saturday(): void
    {
        // In the team since before the week, so all six days are the manager's to fill.
        DB::table('employee_assignments')->update(['started_at' => $this->monday->subWeek()]);

        $body = $this->actingAs($this->manager)->getJson('/api/manager/week?date=2026-12-04')->assertOk()->json();

        $this->assertSame(['2026-11-30', '2026-12-05'], [$body['from'], $body['to']]);
        $sara = $this->row($body, $this->sara);
        $this->assertCount(6, $sara['days']);
        $this->assertEquals([36, 3, 33], [$sara['totals']['day'], $sara['totals']['booked'], $sara['totals']['free']]);
    }

    public function test_an_employee_profile_lists_the_agencies_they_manage(): void
    {
        $names = $this->actingAs($this->admin)->getJson("/api/admin/employees/{$this->manager->id}")->assertOk()->json('employee.work.managed_agencies.*.name');
        $this->assertNotEmpty($names);
        $this->actingAs($this->admin)->getJson("/api/admin/employees/{$this->sara->id}")->assertOk()->assertJsonPath('employee.work.managed_agencies', []);
    }

    public function test_the_admin_sees_each_manager_and_agencies_nobody_manages(): void
    {
        $this->makeAgency('Nobody');

        $body = $this->actingAs($this->admin)->getJson('/api/admin/managers/day')->assertOk()->json();

        $this->assertSame('Mona Manager', $body['managers'][0]['manager']['name']);
        $this->assertEquals([2, 9, 3], [$body['managers'][0]['totals']['people'], $body['managers'][0]['totals']['booked'], $body['managers'][0]['totals']['free']]);
        $this->assertSame(['Nobody'], array_column($body['unmanaged'], 'name'));
        // The people still needing the manager are named, with what is missing.
        $attention = collect($body['managers'][0]['attention'])->keyBy('employee.name');
        $this->assertSame(3, collect($attention)->sum('free') + 0);
        $this->assertNotEmpty($attention);
        $this->actingAs($this->admin)->getJson("/api/admin/managers/{$this->manager->id}/day")->assertOk()->assertJsonPath('totals.people', 2);
        $this->actingAs($this->admin)->getJson("/api/admin/managers/{$this->sara->id}/day")->assertNotFound();
    }

    public function test_an_employee_with_the_permission_can_be_chosen_as_account_manager(): void
    {
        $this->actingAs($this->admin)->getJson('/api/admin/account-managers')->assertOk()
            ->assertJsonFragment(['id' => $this->manager->id])->assertJsonMissing(['id' => $this->sara->id, 'name' => 'Sara']);
        $this->actingAs($this->admin)->patchJson("/api/admin/agencies/{$this->alpha->id}/details", ['account_manager_id' => $this->sara->id])
            ->assertUnprocessable();

        // The saved manager stays acceptable after losing the permission, so other details can still be edited.
        $this->manager->forceFill(['staff_capabilities' => []])->save();
        $this->actingAs($this->admin)->patchJson("/api/admin/agencies/{$this->alpha->id}/details", ['account_manager_id' => $this->manager->id, 'city' => 'Lahore'])
            ->assertOk();
    }

    public function test_a_managers_own_work_is_shown_apart_from_the_team(): void
    {
        $gamma = $this->makeAgency('Gamma');
        $this->manage($gamma, $this->manager);
        $this->book($this->hold($this->manager, $gamma, $this->makeOwner($gamma, 'Gamma owner')), 'scheduled', [[$this->date, 4]]);

        $body = $this->actingAs($this->manager)->getJson('/api/manager/day')->assertOk()->json();

        $this->assertEquals([6, 4, 2], [$body['own']['day'], $body['own']['booked'], $body['own']['free']]);
        $this->assertSame('Gamma', $body['own']['agency']['name']);
        $this->assertSame(['Sara', 'Bilal'], array_column(array_column($body['people'], 'employee'), 'name'));
        $this->assertSame(2, $body['totals']['people']);
        $this->assertNull($this->actingAs($this->admin)->getJson('/api/admin/managers/day')->json('managers.1'));
        $this->actingAs($this->admin)->getJson('/api/admin/managers/day')->assertJsonPath('managers.0.own.booked', 4)->assertJsonPath('managers.0.totals.people', 2);
        $this->actingAs($this->manager)->getJson('/api/manager/week')->assertOk()->assertJsonPath('own.totals.booked', 4);
    }

    public function test_a_manager_sees_the_salaries_of_their_own_team_only_and_each_look_is_recorded(): void
    {
        $outsider = $this->makeEmployee('Omar');
        $delta = $this->makeAgency('Delta');
        $this->hold($outsider, $delta, $this->makeOwner($delta, 'Delta owner'));
        foreach ([$this->sara, $outsider] as $employee) {
            EmployeeLetterDetail::create(['user_id' => $employee->id, 'details' => ['monthly_salary' => 80000, 'currency' => 'PKR', 'passport' => 'SECRET-1']]);
        }

        $response = $this->actingAs($this->manager)->getJson('/api/manager/salaries')->assertOk();

        $this->assertSame(['Sara', 'Bilal'], array_column(array_column($response->json('people'), 'employee'), 'name'));
        $this->assertEquals(80000, $response->json('people.0.salary.amount'));
        $this->assertNull($response->json('people.1.salary'));
        $this->assertStringNotContainsString('SECRET-1', $response->getContent());
        $this->assertSame(2, AuditLog::query()->where('action', 'viewed_team_salary')->where('user_id', $this->manager->id)->count());
        $this->actingAs($this->sara)->getJson('/api/manager/salaries')->assertNotFound();
    }

    public function test_the_permission_opens_no_support_tools(): void
    {
        $this->assertFalse(StaffCapability::any($this->manager));
        $this->assertTrue(StaffCapability::managesAgencies($this->manager));
        $this->assertTrue($this->actingAs($this->manager)->getJson('/api/auth/me')->json('user.manages_agencies'));
    }
}
