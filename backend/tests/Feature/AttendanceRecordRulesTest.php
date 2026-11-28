<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceEvent;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\AttendanceNotice;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** Cases that used to produce wrong records: sign-out, forgotten check-outs, night shifts, leave, leavers and deletion. */
class AttendanceRecordRulesTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    private User $employee;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        AttendanceSetting::current()->update(['auto_close_hours' => 4, 'start_time' => '09:00', 'end_time' => '18:00', 'workdays' => [1, 2, 3, 4, 5], 'timezone' => 'UTC', 'expected_minutes' => 480, 'half_day_minutes' => 240]);
        $this->at('2026-12-01 08:00');
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Eli Employee']);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin']);
        $this->at('2026-12-14 09:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    }

    private function me()
    {
        return $this->actingAs(User::query()->findOrFail($this->employee->id));
    }

    private function asAdmin()
    {
        return $this->actingAs(User::query()->findOrFail($this->admin->id));
    }

    private function record(string $date): AttendanceRecord
    {
        return AttendanceRecord::query()->where('user_id', $this->employee->id)->where('work_date', $date)->firstOrFail();
    }

    public function test_signing_out_keeps_the_day_open_and_says_so_once(): void
    {
        Notification::fake();
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at('2026-12-14 09:10');
        $this->me()->postJson('/api/auth/logout')->assertOk();

        $this->assertNull($this->record('2026-12-14')->check_out_at);
        Notification::assertSentTo($this->employee, AttendanceNotice::class, fn ($n) => str_contains(json_encode((array) $n), 'You are still checked in'));
        $this->me()->getJson('/api/attendance/today')->assertOk()->assertJsonPath('state', 'working');
    }

    public function test_checking_out_stops_a_running_ticket_timer(): void
    {
        $this->buildFixture();
        $ticket = $this->makeTicket('owner', 'Flow', 4);
        $worker = $ticket->workItem->employee;
        $entry = TimeEntry::create(['ticket_id' => $ticket->id, 'work_item_id' => $ticket->work_item_id, 'user_id' => $worker->id, 'entry_date' => now()->toDateString(), 'started_at' => now(), 'source' => 'timer']);

        $this->actingAs($worker)->postJson('/api/attendance/check-in')->assertOk();
        Carbon::setTestNow(now()->addHour());
        $this->actingAs($worker->fresh())->postJson('/api/attendance/check-out')->assertOk();

        $this->assertSame(['checked_out', 60], [$entry->fresh()->stop_reason, $entry->fresh()->minutes]);
    }

    public function test_a_day_without_a_check_out_counts_no_hours_until_it_is_corrected(): void
    {
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at('2026-12-15 07:00');
        $this->artisan('attendance:close-stale')->assertSuccessful();

        $record = $this->record('2026-12-14');
        $this->assertTrue($record->auto_closed);
        $this->assertSame('incomplete', $record->status);
        $this->assertSame([0, 0], [$record->worked_minutes, $record->overtime_minutes]);

        $this->asAdmin()->putJson('/api/admin/attendance/records', ['user_id' => $this->employee->id, 'work_date' => '2026-12-14', 'check_in' => '09:00', 'check_out' => '17:00', 'reason' => 'Confirmed with the team lead.'])->assertOk();
        $this->assertSame(480, $this->record('2026-12-14')->worked_minutes);
    }

    public function test_an_open_day_never_swallows_the_next_one(): void
    {
        AttendanceSetting::current()->update(['auto_close_hours' => 24]);
        $this->me()->postJson('/api/attendance/check-in')->assertOk();

        $this->at('2026-12-15 08:55');
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('work_date', '2026-12-15')->assertJsonPath('repeated', false);
        $this->assertTrue($this->record('2026-12-14')->auto_closed);
    }

    public function test_arriving_after_midnight_for_a_night_shift_is_late_for_the_day_it_started(): void
    {
        AttendanceSetting::current()->update(['start_time' => '22:00', 'end_time' => '06:00']);
        $this->at('2026-12-15 01:30');
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('work_date', '2026-12-14')->assertJsonPath('record.is_late', true)->assertJsonPath('record.late_minutes', 210);
        $this->at('2026-12-15 05:30');
        $this->me()->postJson('/api/attendance/check-out')->assertOk();
        $this->me()->postJson('/api/attendance/check-out')->assertOk()->assertJsonPath('repeated', true);
    }

    public function test_working_on_a_day_off_is_never_late(): void
    {
        $this->at('2026-12-19 11:00'); // a Saturday
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('record.is_late', false)->assertJsonPath('record.off_day_work', true);
    }

    public function test_a_half_day_of_leave_still_allows_check_in_and_a_worked_day_cannot_become_leave(): void
    {
        $id = $this->me()->postJson('/api/attendance/leave', ['type' => 'casual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'half_day' => true, 'reason' => 'Morning appointment.'])->assertCreated()->json('request.id');
        $this->asAdmin()->postJson("/api/admin/attendance/leave/{$id}/approve")->assertOk();
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('state', 'working');

        $full = $this->me()->postJson('/api/attendance/leave', ['type' => 'casual', 'start_date' => '2026-12-11', 'end_date' => '2026-12-11', 'reason' => 'Family matter.'])->assertCreated()->json('request.id');
        $this->asAdmin()->putJson('/api/admin/attendance/records', ['user_id' => $this->employee->id, 'work_date' => '2026-12-11', 'check_in' => '09:00', 'check_out' => '17:00', 'reason' => 'Worked that day.'])->assertOk();
        $this->asAdmin()->postJson("/api/admin/attendance/leave/{$full}/approve")->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->me()->postJson('/api/attendance/leave', ['type' => 'unpaid', 'start_date' => '2026-12-21', 'end_date' => '2226-12-21', 'reason' => 'Far too long.'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
    }

    public function test_absence_starts_at_joining_and_leavers_stay_in_reports(): void
    {
        $new = User::factory()->create(['role' => Role::Employee, 'name' => 'Nia New']); // joins today, 14 December
        $url = '/api/admin/attendance/report?from=2026-12-01&to=2026-12-13';
        $row = collect($this->asAdmin()->getJson($url)->assertOk()->json('rows'))->firstWhere('employee.id', $new->id);
        $this->assertSame([0, 0], [$row['absent'], $row['scheduled_days']]);

        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at('2026-12-14 17:00');
        $this->me()->postJson('/api/attendance/check-out')->assertOk();
        $this->employee->forceFill(['is_active' => false])->save();
        $this->at('2026-12-21 09:00');
        $row = collect($this->asAdmin()->getJson('/api/admin/attendance/report?from=2026-12-14&to=2026-12-18')->assertOk()->json('rows'))->firstWhere('employee.id', $this->employee->id);
        $this->assertSame([1, 0], [$row['present'], $row['absent']]);
    }

    public function test_an_admin_cannot_record_a_time_that_has_not_happened(): void
    {
        $this->asAdmin()->putJson('/api/admin/attendance/records', ['user_id' => $this->employee->id, 'work_date' => '2026-12-14', 'check_in' => '08:00', 'check_out' => '18:00', 'reason' => 'Too early to know.'])
            ->assertUnprocessable()->assertJsonValidationErrors('check_out');
    }

    public function test_rule_changes_are_logged_and_clearing_a_shift_keeps_the_rule_group(): void
    {
        $group = AttendancePolicyGroup::query()->create(['name' => 'Strict']);
        AttendanceSchedule::query()->create(['user_id' => $this->employee->id, 'policy_group_id' => $group->id, 'start_time' => '10:00']);

        $this->asAdmin()->putJson("/api/admin/attendance/schedules/{$this->employee->id}", [])->assertOk();
        $this->assertSame([$group->id, null], AttendanceSchedule::query()->where('user_id', $this->employee->id)->get(['policy_group_id', 'start_time'])->map(fn ($s) => [$s->policy_group_id, $s->start_time])->first());
        $this->asAdmin()->postJson('/api/admin/attendance/holidays', ['date' => '2026-12-25', 'name' => 'Holiday'])->assertOk();
        $this->assertDatabaseHas('attendance_access_audits', ['action' => 'shift_saved', 'actor_id' => $this->admin->id]);
        $this->assertDatabaseHas('attendance_access_audits', ['action' => 'holiday_saved']);
    }

    public function test_rejected_punches_are_counted_on_the_report(): void
    {
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        AttendanceEvent::query()->firstOrFail()->forceFill(['review_status' => 'rejected'])->save();

        $row = collect($this->asAdmin()->getJson('/api/admin/attendance/report?from=2026-12-14&to=2026-12-14')->assertOk()->json('rows'))->firstWhere('employee.id', $this->employee->id);
        $this->assertSame(1, $row['rejected_punches']);
    }

    public function test_an_account_with_attendance_history_cannot_be_deleted(): void
    {
        $this->me()->postJson('/api/attendance/check-in')->assertOk();

        $this->asAdmin()->deleteJson("/api/admin/users/{$this->employee->id}")->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->assertNotNull(User::query()->find($this->employee->id));
        $this->assertSame(1, AttendanceRecord::query()->count());
    }
}
