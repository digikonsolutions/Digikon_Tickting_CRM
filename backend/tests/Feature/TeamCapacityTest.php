<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceSetting;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Team\TeamCapacity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks: approved leave and company holidays lower what a person can take on in the next seven days. */
class TeamCapacityTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, well inside the day in any team timezone.
        $this->travelTo('2027-03-01 08:00:00');
        AttendanceSetting::current()->update(['workdays' => [1, 2, 3, 4, 5]]);
    }

    private function leave(User $user, string $start, string $end, string $status = 'approved', bool $half = false): void
    {
        LeaveRequest::create(['user_id' => $user->id, 'type' => 'sick', 'start_date' => $start, 'end_date' => $end, 'half_day' => $half, 'days' => 1, 'reason' => 'x', 'status' => $status]);
    }

    private function week(User $user): array
    {
        return app(TeamCapacity::class)->for([$user->id])[$user->id];
    }

    public function test_leave_and_holidays_in_the_next_seven_days_lower_capacity(): void
    {
        $person = $this->makeEmployee('Lee');
        $hours = $this->week($person)['weekly'];
        $this->assertSame($hours, $this->week($person)['capacity']);

        // Waiting or refused leave changes nothing, and neither does leave after the window or on a weekly off.
        $this->leave($person, '2027-03-02', '2027-03-02', 'pending');
        $this->leave($person, '2027-03-08', '2027-03-09');
        $this->leave($person, '2027-03-06', '2027-03-07');
        $this->assertSame(0.0, $this->week($person)['days_off']);

        $this->leave($person, '2027-03-03', '2027-03-03');
        $this->leave($person, '2027-03-04', '2027-03-04', 'approved', true);
        AttendanceHoliday::create(['date' => '2027-03-05', 'name' => 'Holiday']);

        $this->assertSame(2.5, $this->week($person)['days_off']);
        $this->assertSame(round($hours * 0.5, 1), $this->week($person)['capacity']);
    }

    public function test_today_is_one_working_day_of_the_week_and_nothing_on_a_day_off(): void
    {
        $person = $this->makeEmployee('Lee');
        $hours = $this->week($person)['weekly'];
        // Monday, five working days: a fifth of the week.
        $this->assertSame(round($hours / 5, 1), $this->week($person)['today']);

        $this->leave($person, '2027-03-01', '2027-03-01', 'approved', true);
        $this->assertSame(round($hours / 5 / 2, 1), $this->week($person)['today']);

        AttendanceHoliday::create(['date' => '2027-03-01', 'name' => 'Holiday']);
        $this->assertSame(0.0, $this->week($person)['today']);

        // Saturday is not a working day.
        $this->travelTo('2027-03-06 08:00:00');
        $this->assertSame(0.0, $this->week($person)['today']);
    }

    public function test_load_screens_use_it_and_say_only_how_many_days(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $lead = $this->makeEmployee('Lena');
        $person = $this->makeEmployee('Lee');
        $space = $this->actingAs($admin)->postJson('/api/team/spaces', ['name' => 'Away', 'members' => [['user_id' => $lead->id, 'is_lead' => true], ['user_id' => $person->id]]])->json('space.id');
        $this->leave($person, '2027-03-01', '2027-03-07');

        $row = collect($this->actingAs($lead)->getJson("/api/team/spaces/{$space}/people")->assertOk()->json('people'))->firstWhere('id', $person->id);
        $this->assertEquals(0, $row['capacity_hours']);
        $this->assertEquals(5, $row['days_off']);
        $this->assertStringNotContainsString('sick', json_encode($row));

        $workload = collect($this->actingAs($lead)->getJson('/api/team/dashboard')->json('workload'))->firstWhere('user.id', $person->id);
        $this->assertEquals(5, $workload['days_off']);
        $this->actingAs($lead)->getJson('/api/team/employees')->assertOk()->assertJsonFragment(['days_off' => 5]);
        // A plain member sees no load, so no days off either.
        $this->actingAs($person)->getJson("/api/team/spaces/{$space}/people")->assertJsonMissingPath('people.0.days_off');
    }

    public function test_the_dashboard_counts_hours_left_and_hours_over(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $busy = $this->makeEmployee('Busy');
        $calm = $this->makeEmployee('Calm');
        $space = $this->actingAs($admin)->postJson('/api/team/spaces', ['name' => 'Load', 'members' => [['user_id' => $busy->id], ['user_id' => $calm->id]]])->json('space.id');
        $list = $this->postJson("/api/team/spaces/{$space}/lists", ['name' => 'Work'])->json('list.id');
        $week = $this->week($busy)['capacity'];
        $this->postJson("/api/team/lists/{$list}/tasks", ['title' => 'Big', 'assignee_ids' => [$busy->id], 'estimate_hours' => $week + 4])->assertCreated();
        $this->postJson("/api/team/lists/{$list}/tasks", ['title' => 'Small', 'assignee_ids' => [$calm->id], 'estimate_hours' => 6])->assertCreated();

        $summary = $this->getJson('/api/team/dashboard')->json('summary');
        $this->assertSame(1, $summary['over_capacity']);
        $this->assertEquals(4, $summary['overload_hours']);
        // Only the person with room has hours left; the overload is not taken off them.
        $this->assertEquals($this->week($calm)['capacity'] - 6, $summary['free_hours']);
        $this->assertEquals($week + 10, $summary['planned_hours']);
    }
}
