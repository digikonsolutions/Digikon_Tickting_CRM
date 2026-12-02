<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AgencyContract;
use App\Models\EmployeeAssignment;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\WorkItem;
use App\Notifications\PlanHoursNotice;
use App\Services\PlanHours;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Plan hours are one shared pool for a month of the plan; when they are worked the plan ends, days left or not. */
class PlanHoursTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $employee;

    private EmployeeAssignment $assignment;

    private AgencyContract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scheduling.require_timeline_review' => false, 'scheduling.max_projects_in_progress' => 5, 'attendance.require_check_in_for_work' => false, 'scheduling.admin_only_scheduling' => true]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 10:00', config('app.timezone')));
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-02 10:00', config('app.timezone')));
        $this->setUpWeek();
        Notification::fake();
        $agency = $this->makeAgency('Northwind');
        $this->owner = $this->makeOwner($agency);
        $this->employee = $this->makeEmployee('Ed Employee');
        $this->assignment = $this->hold($this->employee, $agency, $this->owner);
        $this->contract = AgencyContract::create(['agency_id' => $agency->id, 'plan_name' => 'Builder', 'status' => 'active', 'hours_per_month' => 10, 'start_date' => '2026-11-21', 'end_date' => '2026-12-21']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function project(float $hours, string $date = '2026-12-07'): WorkItem
    {
        return $this->book($this->assignment, 'scheduled', [[CarbonImmutable::parse($date), $hours]], CarbonImmutable::parse('2026-12-20'));
    }

    private function pool(): PlanHours
    {
        return app(PlanHours::class);
    }

    public function test_a_plan_month_runs_from_the_start_date_not_the_week_or_calendar_month(): void
    {
        $at = fn (string $date) => PlanHours::period($this->contract, CarbonImmutable::parse($date, config('app.timezone')));
        $this->assertSame(['start' => '2026-11-21', 'end' => '2026-12-21'], $at('2026-12-02'));
        $this->assertSame(['start' => '2026-11-21', 'end' => '2026-12-21'], $at('2026-12-21'));

        $this->contract->end_date = '2027-03-20';
        $this->assertSame(['start' => '2026-11-21', 'end' => '2026-12-20'], $at('2026-12-02'));
        $this->assertSame(['start' => '2027-01-21', 'end' => '2027-02-20'], $at('2027-02-01'));
    }

    public function test_hours_given_to_projects_come_out_of_one_monthly_pool(): void
    {
        $this->project(6, '2026-11-24');   // an earlier week of the same plan month
        $summary = $this->pool()->summary($this->assignment->agency_id);
        $this->assertSame([10.0, 6.0, 4.0], [$summary['included'], $summary['booked'], $summary['bookable']]);

        $body = ['assignment_id' => $this->assignment->id, 'title' => 'Second', 'description' => 'Work.', 'estimated_hours' => 5];
        $this->actingAs($this->owner)->postJson('/api/agency/projects', $body)->assertUnprocessable()->assertJsonValidationErrors('estimated_hours');

        $second = $this->project(1);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \DB::transaction(fn () => $this->pool()->guard($this->assignment->agency_id, $second->id, 'days', fn () => $second->allocations()->create(['employee_id' => $this->employee->id, 'work_date' => '2026-12-14', 'hours' => 4])));
    }

    public function test_the_plan_ends_when_the_hours_are_worked_even_with_days_left(): void
    {
        $project = $this->project(10);
        $this->actingAs($this->employee)->postJson("/api/work-items/{$project->id}/start")->assertOk();
        $this->postJson("/api/work-items/{$project->id}/time", ['entry_date' => '2026-12-02', 'minutes' => 360])->assertCreated();
        $this->assertSame('active', $this->contract->fresh()->status);

        // More than is left is refused.
        $this->postJson("/api/work-items/{$project->id}/time", ['entry_date' => '2026-12-01', 'minutes' => 300])->assertUnprocessable()->assertJsonValidationErrors('minutes');

        $this->postJson("/api/work-items/{$project->id}/time", ['entry_date' => '2026-12-01', 'minutes' => 240])->assertCreated();
        $contract = $this->contract->fresh();
        $this->assertSame('expired', $contract->status);
        $this->assertNotNull($contract->hours_exhausted_at);
        Notification::assertSentTo($this->owner, PlanHoursNotice::class);

        $this->postJson("/api/work-items/{$project->id}/time/start")->assertUnprocessable()->assertJsonValidationErrors('project');
        $this->actingAs($this->owner)->postJson('/api/agency/projects', ['assignment_id' => $this->assignment->id, 'title' => 'More', 'description' => 'x', 'estimated_hours' => 1])->assertUnprocessable();
        $this->getJson('/api/agency/dashboard')->assertOk()->assertJsonPath('dashboard.plan_hours.ended', true)->assertJsonPath('dashboard.plan_hours.remaining', 0);

        // Renewing opens it again.
        $contract->forceFill(['status' => 'active', 'start_date' => '2026-12-02', 'end_date' => '2027-01-02'])->save();
        $this->assertFalse($this->pool()->ended($this->assignment->agency_id));
    }

    public function test_a_running_timer_is_stopped_when_it_reaches_the_pool(): void
    {
        $project = $this->project(10);
        $this->actingAs($this->employee)->postJson("/api/work-items/{$project->id}/start")->assertOk();
        $this->contract->forceFill(['hours_per_month' => 1])->save();
        $this->postJson("/api/work-items/{$project->id}/time/start")->assertCreated();

        $later = '2026-12-02 11:05';
        CarbonImmutable::setTestNow(CarbonImmutable::parse($later, config('app.timezone')));
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($later, config('app.timezone')));
        $this->artisan('plans:check-hours')->assertSuccessful();

        $this->assertSame('expired', $this->contract->fresh()->status);
        $this->assertSame(0, TimeEntry::query()->whereNull('ended_at')->where('source', 'timer')->count());
    }
}
