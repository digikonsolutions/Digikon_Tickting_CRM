<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceAudit;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Tests\TestCase;

/** Monday 2026-12-14 is the working day used throughout; the policy runs in UTC (09:00-18:00, 15 min grace, 4 h half-day line). */
class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // The tests use an 8-hour day (the app default is 6): 480 expected, a 240 half-day line.
        AttendanceSetting::current()->update(['auto_close_hours' => 4, 'start_time' => '09:00', 'end_time' => '18:00', 'workdays' => [1, 2, 3, 4, 5], 'timezone' => 'UTC', 'expected_minutes' => 480, 'half_day_minutes' => 240]);
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Eli Employee']);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin']);
        $this->at('2026-12-14 08:55');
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

    // ------------------------------------------------------------ the day

    public function test_a_normal_day_is_checked_in_broken_and_checked_out_with_the_right_numbers(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('state', 'working')->assertJsonPath('record.status', 'present');

        $this->at('2026-12-14 12:00');
        $this->me()->postJson('/api/attendance/break/start')->assertOk()->assertJsonPath('state', 'on_break');
        $this->at('2026-12-14 12:30');
        $this->me()->postJson('/api/attendance/break/end')->assertOk()->assertJsonPath('state', 'working');

        $this->at('2026-12-14 17:30');
        $this->me()->postJson('/api/attendance/check-out')->assertOk()
            ->assertJsonPath('state', 'finished')
            ->assertJsonPath('record.span_minutes', 510)
            ->assertJsonPath('record.break_minutes', 30)
            ->assertJsonPath('record.worked_minutes', 480)
            ->assertJsonPath('record.status', 'present')
            ->assertJsonPath('record.overtime_minutes', 0);

        $this->assertSame(1, AttendanceRecord::query()->count());
    }

    public function test_attendance_duration_working_time_and_ticket_time_are_kept_apart(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 11:00');
        $this->me()->postJson('/api/attendance/check-out');

        $day = $this->me()->getJson('/api/attendance/days?from=2026-12-14&to=2026-12-14')->assertOk()->json('days.0');
        $this->assertSame(120, $day['record']['span_minutes']);
        $this->assertSame(0, $day['tracked_minutes'], 'ticket time never counts as attendance');
        $this->assertSame('half_day', $day['status'], 'two hours is under the half-day line');
    }

    public function test_the_live_state_counts_up_while_checked_in(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 10:10');

        $this->me()->getJson('/api/attendance/today')->assertOk()
            ->assertJsonPath('state', 'working')
            ->assertJsonPath('record.worked_minutes', 70)
            ->assertJsonPath('next_actions', ['break_start', 'check_out']);
    }

    // ------------------------------------------------------------ edge cases

    public function test_repeating_an_action_never_creates_a_second_record_or_break(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in')->assertJsonPath('repeated', false);
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('repeated', true);

        $this->at('2026-12-14 10:00');
        $this->me()->postJson('/api/attendance/break/start')->assertJsonPath('repeated', false);
        $this->me()->postJson('/api/attendance/break/start')->assertOk()->assertJsonPath('repeated', true);
        $this->assertSame(1, AttendanceRecord::query()->first()->breaks()->count());

        $this->at('2026-12-14 10:20');
        $this->me()->postJson('/api/attendance/break/end')->assertJsonPath('repeated', false);
        $this->me()->postJson('/api/attendance/break/end')->assertOk()->assertJsonPath('repeated', true);

        $this->at('2026-12-14 17:00');
        $this->me()->postJson('/api/attendance/check-out')->assertJsonPath('repeated', false);
        $this->me()->postJson('/api/attendance/check-out')->assertOk()->assertJsonPath('repeated', true);
        $this->assertSame(1, AttendanceRecord::query()->count());
    }

    public function test_checking_in_again_the_same_day_reopens_the_one_record(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 13:00');
        $this->me()->postJson('/api/attendance/check-out');

        $this->at('2026-12-14 14:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('state', 'working')->assertJsonPath('record.worked_minutes', 240);
        $this->assertSame(1, AttendanceRecord::query()->count());
    }

    public function test_breaks_and_check_out_need_an_active_check_in(): void
    {
        $this->me()->postJson('/api/attendance/break/start')->assertUnprocessable()->assertJsonValidationErrors('break_start');
        $this->me()->postJson('/api/attendance/break/end')->assertUnprocessable()->assertJsonValidationErrors('break_end');
        $this->me()->postJson('/api/attendance/check-out')->assertUnprocessable()->assertJsonValidationErrors('check_out');
    }

    public function test_checking_out_ends_a_break_that_was_left_open(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 15:00');
        $this->me()->postJson('/api/attendance/break/start');
        $this->at('2026-12-14 15:40');
        $this->me()->postJson('/api/attendance/check-out')->assertOk()->assertJsonPath('record.break_minutes', 40)->assertJsonPath('record.worked_minutes', 360);

        $this->assertNull(\App\Models\AttendanceBreak::query()->whereNull('ended_at')->first());
    }

    public function test_late_arrival_respects_the_grace_period(): void
    {
        $this->at('2026-12-14 09:14');
        $this->me()->postJson('/api/attendance/check-in')->assertJsonPath('record.is_late', false)->assertJsonPath('record.status', 'present');
        AttendanceRecord::query()->delete();

        $this->at('2026-12-15 09:16');
        $this->me()->postJson('/api/attendance/check-in')->assertJsonPath('record.is_late', true)->assertJsonPath('record.late_minutes', 16)->assertJsonPath('record.status', 'late');
    }

    public function test_a_forgotten_check_out_is_closed_as_incomplete_and_the_employee_is_told_once(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');

        $this->at('2026-12-14 21:00'); // shift ends 18:00, window 4 h = 22:00: not yet
        $this->artisan('attendance:close-stale')->assertSuccessful();
        $this->assertNull(AttendanceRecord::query()->first()->check_out_at);

        $this->at('2026-12-14 22:30');
        $this->artisan('attendance:close-stale')->assertSuccessful();
        $this->artisan('attendance:close-stale')->assertSuccessful();

        $record = AttendanceRecord::query()->first();
        $this->assertSame('incomplete', $record->status);
        $this->assertTrue($record->auto_closed);
        $this->assertSame('18:00', $record->check_out_at->setTimezone('UTC')->format('H:i'));
        $this->assertSame(1, DatabaseNotification::query()->where('data->kind', 'missed_check_out')->count());

        // The next morning the employee can check in normally.
        $this->at('2026-12-15 09:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('state', 'working');
    }

    public function test_a_still_open_day_is_closed_lazily_when_the_employee_returns(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');

        $this->at('2026-12-15 09:00');
        $this->me()->getJson('/api/attendance/today')->assertOk()->assertJsonPath('state', 'not_started');
        $this->assertSame('incomplete', AttendanceRecord::query()->first()->status);
    }

    public function test_the_day_follows_the_employees_own_timezone(): void
    {
        EmployeeProfile::query()->forceCreate(['user_id' => $this->employee->id, 'timezone' => 'Asia/Tokyo']);

        // 23:30 UTC on Monday is 08:30 Tuesday in Tokyo, before the 09:00 shift start there.
        $this->at('2026-12-14 23:30');
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('work_date', '2026-12-15')->assertJsonPath('timezone', 'Asia/Tokyo')->assertJsonPath('record.is_late', false);
    }

    public function test_only_employees_can_use_self_service_and_only_admins_can_manage(): void
    {
        $this->actingAs($this->admin)->postJson('/api/attendance/check-in')->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/attendance/today')->assertForbidden();
        $this->me()->getJson('/api/admin/attendance/overview')->assertForbidden();
        $this->me()->getJson('/api/admin/attendance/settings')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/attendance/check-in')->assertUnauthorized();
    }

    public function test_the_actions_are_rate_limited(): void
    {
        $status = 200;
        for ($i = 0; $i < 40 && $status !== 429; $i++) {
            $status = $this->me()->postJson('/api/attendance/break/end')->status();
        }
        $this->assertSame(429, $status);
    }

    public function test_check_in_and_out_send_a_quiet_confirmation_the_user_can_turn_off(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 17:00');
        $this->me()->postJson('/api/attendance/check-out');

        $this->assertSame(['check_in', 'check_out'], DatabaseNotification::query()->where('notifiable_id', $this->employee->id)->orderBy('created_at')->get()->map(fn ($n) => $n->data['kind'])->all());
        $this->assertContains('attendance_activity', array_column($this->me()->getJson('/api/notifications/preferences')->json('preferences') ?? [], 'type'));
    }

    // ------------------------------------------------------------ calendar statuses

    public function test_days_show_holidays_weekly_offs_absences_and_leave(): void
    {
        AttendanceHoliday::create(['date' => '2026-12-09', 'name' => 'Founders day']);
        LeaveRequest::create(['user_id' => $this->employee->id, 'type' => 'annual', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'days' => 1, 'reason' => 'Trip', 'status' => 'approved']);
        $this->employee->employeeProfile()->updateOrCreate([], ['join_date' => '2026-12-07']); // attendance is counted from here
        $this->at('2026-12-14 08:55');

        $days = collect($this->me()->getJson('/api/attendance/days?from=2026-12-08&to=2026-12-15')->assertOk()->json('days'))->keyBy('date');

        $this->assertSame('absent', $days['2026-12-08']['status']);
        $this->assertSame('holiday', $days['2026-12-09']['status']);
        $this->assertSame('Founders day', $days['2026-12-09']['holiday']);
        $this->assertSame('on_leave', $days['2026-12-10']['status']);
        $this->assertNull($days['2026-12-11']['status'] === 'absent' ? null : 'x');
        $this->assertSame('weekly_off', $days['2026-12-13']['status']);
        $this->assertNull($days['2026-12-14']['status'], 'today, not checked in yet');
        $this->assertNull($days['2026-12-15']['status'], 'a future day');
    }

    public function test_approved_leave_blocks_checking_in_that_day(): void
    {
        LeaveRequest::create(['user_id' => $this->employee->id, 'type' => 'sick', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'days' => 1, 'reason' => 'Flu', 'status' => 'approved']);

        $this->me()->getJson('/api/attendance/today')->assertJsonPath('day_kind', 'leave')->assertJsonPath('next_actions', []);
        $this->me()->postJson('/api/attendance/check-in')->assertUnprocessable()->assertJsonValidationErrors('check_in');
    }

    public function test_working_on_a_weekly_off_counts_as_present_and_is_flagged(): void
    {
        $this->at('2026-12-13 09:00'); // Sunday
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('day_kind', 'weekly_off')->assertJsonPath('record.off_day_work', true);
    }

    public function test_overtime_counts_only_beyond_the_threshold(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 18:20'); // 560 min: 480 + 30 threshold is 510
        $this->me()->postJson('/api/attendance/check-out')->assertJsonPath('record.overtime_minutes', 80);
    }

    // ------------------------------------------------------------ corrections

    public function test_a_correction_is_requested_approved_and_applied_with_an_audit_trail(): void
    {
        $this->at('2026-12-15 10:00');
        $this->me()->postJson('/api/attendance/corrections', ['work_date' => '2026-12-14', 'kind' => 'missed_day', 'check_in' => '09:00', 'check_out' => '17:30', 'reason' => 'My laptop died.'])
            ->assertCreated()->assertJsonPath('correction.status', 'pending');
        $this->assertSame(1, DatabaseNotification::query()->where('notifiable_id', $this->admin->id)->where('data->kind', 'correction_requested')->count());

        $id = \App\Models\AttendanceCorrection::query()->value('id');
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/corrections/{$id}/approve", ['note' => 'Ok'])->assertOk()->assertJsonPath('correction.status', 'approved');

        $record = AttendanceRecord::query()->where('work_date', '2026-12-14')->first();
        $this->assertSame(510, $record->worked_minutes);
        $this->assertTrue($record->adjusted);
        $this->assertSame(1, AttendanceAudit::query()->where('action', 'correction_approved')->count());
        $this->assertSame(1, DatabaseNotification::query()->where('notifiable_id', $this->employee->id)->where('data->kind', 'correction_decided')->count());

        $this->actingAs($this->admin)->postJson("/api/admin/attendance/corrections/{$id}/approve")->assertUnprocessable();
    }

    public function test_correction_rules_one_pending_per_day_the_window_and_the_future(): void
    {
        $this->at('2026-12-15 10:00');
        $body = ['work_date' => '2026-12-14', 'kind' => 'missed_day', 'check_in' => '09:00', 'check_out' => '17:00', 'reason' => 'Forgot to check in'];
        $this->me()->postJson('/api/attendance/corrections', $body)->assertCreated();
        $this->me()->postJson('/api/attendance/corrections', $body)->assertUnprocessable()->assertJsonValidationErrors('work_date');

        $this->me()->postJson('/api/attendance/corrections', [...$body, 'work_date' => '2026-12-16'])->assertUnprocessable();
        $this->me()->postJson('/api/attendance/corrections', [...$body, 'work_date' => '2026-11-01'])->assertUnprocessable();
        $this->me()->postJson('/api/attendance/corrections', [...$body, 'work_date' => '2026-12-11', 'check_out' => '08:00'])->assertUnprocessable()->assertJsonValidationErrors('check_out');
        $this->me()->postJson('/api/attendance/corrections', [...$body, 'work_date' => '2026-12-10', 'check_in' => null])->assertUnprocessable()->assertJsonValidationErrors('check_in');
    }

    public function test_a_rejection_needs_a_reason_and_changes_nothing_and_a_pending_request_can_be_cancelled(): void
    {
        $this->at('2026-12-15 10:00');
        $this->me()->postJson('/api/attendance/corrections', ['work_date' => '2026-12-14', 'kind' => 'missed_day', 'check_in' => '09:00', 'check_out' => '17:00', 'reason' => 'Forgot to check in']);
        $id = \App\Models\AttendanceCorrection::query()->value('id');

        $this->actingAs($this->admin)->postJson("/api/admin/attendance/corrections/{$id}/reject", [])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/corrections/{$id}/reject", ['note' => 'Not on the logs'])->assertOk()->assertJsonPath('correction.status', 'rejected');
        $this->assertSame(0, AttendanceRecord::query()->count());

        $this->me()->postJson('/api/attendance/corrections', ['work_date' => '2026-12-14', 'kind' => 'missed_day', 'check_in' => '09:00', 'check_out' => '17:00', 'reason' => 'Trying again'])->assertCreated();
        $next = \App\Models\AttendanceCorrection::query()->latest('id')->value('id');
        $this->me()->deleteJson("/api/attendance/corrections/{$next}")->assertOk()->assertJsonPath('correction.status', 'cancelled');
    }

    public function test_an_employee_cannot_cancel_someone_elses_request(): void
    {
        $other = User::factory()->create(['role' => Role::Employee]);
        $this->at('2026-12-15 10:00');
        $this->actingAs($other)->postJson('/api/attendance/corrections', ['work_date' => '2026-12-14', 'kind' => 'missed_day', 'check_in' => '09:00', 'check_out' => '17:00', 'reason' => 'Forgot to check in']);
        $id = \App\Models\AttendanceCorrection::query()->value('id');

        $this->me()->deleteJson("/api/attendance/corrections/{$id}")->assertNotFound();
    }

    public function test_an_admin_can_edit_a_day_directly_with_a_reason_and_it_is_audited(): void
    {
        $this->at('2026-12-15 10:00');
        $this->actingAs($this->admin)->putJson('/api/admin/attendance/records', ['user_id' => $this->employee->id, 'work_date' => '2026-12-14', 'check_in' => '09:30', 'check_out' => '18:00', 'reason' => 'Confirmed with the team lead'])
            ->assertOk()->assertJsonPath('record.worked_minutes', 510)->assertJsonPath('record.adjusted', true);
        $this->actingAs($this->admin)->putJson('/api/admin/attendance/records', ['user_id' => $this->employee->id, 'work_date' => '2026-12-14', 'check_in' => '09:00', 'reason' => 'x'])->assertUnprocessable();

        $audit = AttendanceAudit::query()->first();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame('admin_edit', $audit->action);
    }

    // ------------------------------------------------------------ leave

    public function test_leave_is_requested_counted_over_working_days_and_decided(): void
    {
        AttendanceHoliday::create(['date' => '2026-12-17', 'name' => 'Holiday']);
        $this->at('2026-12-14 09:00');

        // Mon 14 .. Sun 20: five working days minus the Thursday holiday = 4.
        $this->me()->postJson('/api/attendance/leave', ['type' => 'annual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-20', 'reason' => 'Family trip'])
            ->assertCreated()->assertJsonPath('request.days', 4)->assertJsonPath('request.status', 'pending');
        $this->assertSame(1, DatabaseNotification::query()->where('notifiable_id', $this->admin->id)->where('data->kind', 'leave_requested')->count());

        $balance = collect($this->me()->getJson('/api/attendance/leave')->json('balances'))->firstWhere('type', 'annual');
        $this->assertEquals(4, $balance['pending']);
        $this->assertEquals(10, $balance['remaining']);

        $id = LeaveRequest::query()->value('id');
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/leave/{$id}/approve")->assertOk()->assertJsonPath('request.status', 'approved');
        $balance = collect($this->me()->getJson('/api/attendance/leave')->json('balances'))->firstWhere('type', 'annual');
        $this->assertEquals(4, $balance['used']);
        $this->assertEquals(0, $balance['pending']);
    }

    public function test_leave_validation_overlap_balance_and_half_days(): void
    {
        $this->at('2026-12-14 09:00');
        $ok = ['type' => 'casual', 'start_date' => '2026-12-21', 'end_date' => '2026-12-22', 'reason' => 'Errands'];
        $this->me()->postJson('/api/attendance/leave', $ok)->assertCreated();
        $this->me()->postJson('/api/attendance/leave', [...$ok, 'start_date' => '2026-12-22', 'end_date' => '2026-12-23'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->me()->postJson('/api/attendance/leave', [...$ok, 'start_date' => '2026-12-24', 'end_date' => '2026-12-23'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->me()->postJson('/api/attendance/leave', [...$ok, 'start_date' => '2026-12-26', 'end_date' => '2026-12-27'])->assertUnprocessable(); // weekend only
        $this->me()->postJson('/api/attendance/leave', [...$ok, 'type' => 'sick', 'start_date' => '2026-12-28', 'end_date' => '2027-01-15'])->assertUnprocessable()->assertJsonValidationErrors('type'); // over the sick allowance
        $this->me()->postJson('/api/attendance/leave', [...$ok, 'start_date' => '2026-12-24', 'end_date' => '2026-12-24', 'half_day' => true])->assertCreated()->assertJsonPath('request.days', 0.5);
        $this->me()->postJson('/api/attendance/leave', [...$ok, 'type' => 'unknown', 'start_date' => '2026-12-30', 'end_date' => '2026-12-30'])->assertUnprocessable();
    }

    public function test_leave_can_be_rejected_with_a_reason_and_withdrawn_while_pending(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/leave', ['type' => 'annual', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'reason' => 'Day off'])->assertCreated();
        $id = LeaveRequest::query()->value('id');

        $this->actingAs($this->admin)->postJson("/api/admin/attendance/leave/{$id}/reject", [])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/leave/{$id}/reject", ['note' => 'Release week'])->assertOk()->assertJsonPath('request.status', 'rejected');
        $this->me()->deleteJson("/api/attendance/leave/{$id}")->assertUnprocessable(); // already decided

        $this->me()->postJson('/api/attendance/leave', ['type' => 'annual', 'start_date' => '2026-12-22', 'end_date' => '2026-12-22', 'reason' => 'Day off'])->assertCreated();
        $second = LeaveRequest::query()->latest('id')->value('id');
        $this->me()->deleteJson("/api/attendance/leave/{$second}")->assertOk()->assertJsonPath('request.status', 'cancelled');
    }

    // ------------------------------------------------------------ admin views

    public function test_the_board_shows_who_is_in_late_absent_on_leave_and_incomplete(): void
    {
        $late = User::factory()->create(['role' => Role::Employee, 'name' => 'Lia Late']);
        $leave = User::factory()->create(['role' => Role::Employee, 'name' => 'Leo Leave']);
        $quiet = User::factory()->create(['role' => Role::Employee, 'name' => 'Quinn Quiet']);
        LeaveRequest::create(['user_id' => $leave->id, 'type' => 'annual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);

        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 09:40');
        $this->actingAs($late)->postJson('/api/attendance/check-in');

        $board = $this->actingAs($this->admin)->getJson('/api/admin/attendance/overview?date=2026-12-14')->assertOk()->json();
        $rows = collect($board['rows'])->keyBy(fn ($row) => $row['employee']['name']);

        $this->assertSame(4, $board['counts']['employees']);
        $this->assertSame(2, $board['counts']['checked_in']);
        $this->assertSame(1, $board['counts']['late']);
        $this->assertSame(1, $board['counts']['on_leave']);
        $this->assertSame(1, $board['counts']['not_in_yet']);
        $this->assertTrue($rows['Quinn Quiet']['overdue']);
        $this->assertSame('on_leave', $rows['Leo Leave']['status']);
        $this->assertSame('working', $rows['Eli Employee']['live']);
    }

    public function test_records_can_be_searched_and_filtered(): void
    {
        $this->at('2026-12-14 09:30');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 17:00');
        $this->me()->postJson('/api/attendance/check-out');

        $this->actingAs($this->admin)->getJson('/api/admin/attendance/records?search=eli&status=late&from=2026-12-01&to=2026-12-31')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('records.0.employee.name', 'Eli Employee');
        $this->actingAs($this->admin)->getJson('/api/admin/attendance/records?search=zzz')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->actingAs($this->admin)->getJson('/api/admin/attendance/records?status=bogus')->assertUnprocessable();
    }

    public function test_the_report_totals_a_range_and_exports_a_safe_csv(): void
    {
        $this->at('2026-12-14 09:00');
        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 17:00');
        $this->me()->postJson('/api/attendance/check-out');
        $this->at('2026-12-15 09:00');

        $json = $this->actingAs($this->admin)->getJson('/api/admin/attendance/report?from=2026-12-14&to=2026-12-15')->assertOk()->json('rows.0');
        $this->assertSame(1, $json['present']);
        $this->assertSame(480, $json['worked_minutes']);

        $csv = $this->actingAs($this->admin)->get('/api/admin/attendance/report?from=2026-12-14&to=2026-12-15&format=csv&type=daily');
        $csv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Eli Employee', $body);
        $this->assertStringContainsString('Working minutes', $body);
        $this->actingAs($this->admin)->getJson('/api/admin/attendance/report?from=2026-01-01&to=2026-12-31')->assertUnprocessable(); // over six months
    }

    public function test_settings_change_the_rules_and_a_personal_schedule_overrides_them(): void
    {
        $this->actingAs($this->admin)->putJson('/api/admin/attendance/settings', [
            'timezone' => 'UTC', 'workdays' => [1, 2, 3, 4, 5], 'start_time' => '09:00', 'end_time' => '18:00', 'expected_minutes' => 480, 'grace_minutes' => 30,
            'half_day_minutes' => 240, 'break_allowed_minutes' => 60, 'overtime_enabled' => true, 'overtime_threshold_minutes' => 30, 'auto_close_hours' => 4,
            'reminders_enabled' => true, 'checkin_reminder_minutes' => 15, 'checkout_reminder_minutes' => 30, 'correction_window_days' => 14,
        ])->assertOk()->assertJsonPath('settings.grace_minutes', 30);
        $this->at('2026-12-14 09:25');
        $this->me()->postJson('/api/attendance/check-in')->assertJsonPath('record.is_late', false);
        AttendanceRecord::query()->delete();

        $this->actingAs($this->admin)->putJson("/api/admin/attendance/schedules/{$this->employee->id}", ['start_time' => '10:00', 'end_time' => '19:00'])->assertOk();
        $this->at('2026-12-15 09:00');
        $this->me()->postJson('/api/attendance/check-in')->assertJsonPath('record.is_late', false)->assertJsonPath('schedule.start_time', '10:00');

        $this->actingAs($this->admin)->putJson('/api/admin/attendance/settings', ['workdays' => [], 'start_time' => 'x'])->assertUnprocessable();
    }

    public function test_reminders_are_sent_once_and_only_when_due(): void
    {
        $this->at('2026-12-14 09:10');
        $this->artisan('attendance:remind')->assertSuccessful();
        $this->assertSame(0, DatabaseNotification::query()->where('data->kind', 'checkin_reminder')->count(), 'inside the reminder delay');

        $this->at('2026-12-14 09:30');
        $this->artisan('attendance:remind')->assertSuccessful();
        $this->artisan('attendance:remind')->assertSuccessful();
        $this->assertSame(1, DatabaseNotification::query()->where('data->kind', 'checkin_reminder')->count());

        $this->me()->postJson('/api/attendance/check-in');
        $this->at('2026-12-14 18:40');
        $this->artisan('attendance:remind')->assertSuccessful();
        $this->artisan('attendance:remind')->assertSuccessful();
        $this->assertSame(1, DatabaseNotification::query()->where('data->kind', 'checkout_reminder')->count());

        // No reminder on a weekly off.
        $this->at('2026-12-19 09:30');
        $this->artisan('attendance:remind')->assertSuccessful();
        $this->assertSame(1, DatabaseNotification::query()->where('data->kind', 'checkin_reminder')->count());
    }
}
