<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\MonitoringConsent;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\AttendanceNotice;
use App\Services\MonitoringPolicy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** Work needs a check-in; long days are not lost; overtime and day-off work are counted apart and approved. */
class WorkRulesTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.require_check_in_for_work' => true, 'scheduling.require_timeline_review' => false, 'scheduling.admin_only_scheduling' => false]);
        $this->at('2026-11-02 08:00');
        $this->buildFixture();
        $this->ticket = $this->makeTicket('owner', 'Flow', 4);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Karachi'));
    }

    private function me()
    {
        return $this->actingAs($this->u['employee']->fresh());
    }

    private function asAdmin()
    {
        return $this->actingAs($this->u['admin']->fresh());
    }

    private function punch(string $in, string $out, array $body = []): void
    {
        $this->at($in);
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at($out);
        $this->me()->postJson('/api/attendance/check-out', $body)->assertOk();
    }

    private function record(string $date): AttendanceRecord
    {
        return AttendanceRecord::query()->where('user_id', $this->u['employee']->id)->where('work_date', $date)->firstOrFail();
    }

    public function test_work_starts_only_while_checked_in(): void
    {
        $id = $this->ticket->id;
        $this->at('2026-11-16 11:00');
        $refused = fn ($response) => $response->assertUnprocessable()->assertJsonValidationErrors('attendance');

        $refused($this->me()->postJson("/api/tickets/{$id}/transitions", ['action' => 'start']));
        $this->assertSame('todo', $this->ticket->fresh()->status);
        $refused($this->me()->postJson("/api/tickets/{$id}/time", ['entry_date' => '2026-11-16', 'minutes' => 60]));

        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->me()->postJson("/api/tickets/{$id}/transitions", ['action' => 'start'])->assertOk();
        $this->me()->postJson("/api/tickets/{$id}/time/start")->assertCreated();
        $this->at('2026-11-16 12:00');
        $this->me()->postJson('/api/time/stop')->assertOk();

        $this->me()->postJson('/api/attendance/check-out')->assertOk();
        $refused($this->me()->postJson("/api/tickets/{$id}/time/start"));
        // The day was attended, so time for it can still be added by hand; a day without attendance cannot.
        $this->me()->postJson("/api/tickets/{$id}/time", ['entry_date' => '2026-11-16', 'minutes' => 30])->assertCreated();
        $refused($this->me()->postJson("/api/tickets/{$id}/time", ['entry_date' => '2026-11-13', 'minutes' => 30]));
        $this->assertSame(2, TimeEntry::query()->count());
    }

    public function test_where_the_extension_is_required_work_starts_only_while_it_is_connected(): void
    {
        config(['activity.require_extension_for_work' => true]);
        $id = $this->ticket->id;
        $refused = fn ($response) => $response->assertUnprocessable()->assertJsonValidationErrors('attendance');
        $checkIn = fn () => $this->me()->getJson('/api/browser-history/status', ['X-Digikon-Extension' => '1.3.0'])->assertOk();
        app(MonitoringPolicy::class)->accept($this->u['employee'], null);

        $this->at('2026-11-16 11:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk(); // attendance itself does not need the extension
        $refused($this->me()->postJson("/api/tickets/{$id}/transitions", ['action' => 'start']));
        $this->me()->getJson('/api/browser-history/me')->assertJsonPath('extension_required', true)->assertJsonPath('extension_connected', false);

        $checkIn();
        $this->me()->postJson("/api/tickets/{$id}/transitions", ['action' => 'start'])->assertOk();
        $this->me()->postJson("/api/tickets/{$id}/time/start")->assertCreated();

        // The browser was closed: what runs can be stopped, nothing new starts.
        $this->at('2026-11-16 11:10');
        $this->me()->postJson('/api/time/stop')->assertOk();
        $refused($this->me()->postJson("/api/tickets/{$id}/time/start"));
        $checkIn();
        $this->me()->postJson("/api/tickets/{$id}/time/start")->assertCreated();
    }

    public function test_the_extension_also_needs_the_accepted_notice(): void
    {
        config(['activity.require_extension_for_work' => true]);
        MonitoringConsent::query()->where('user_id', $this->u['employee']->id)->delete();
        $this->at('2026-11-16 11:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->me()->getJson('/api/browser-history/status', ['X-Digikon-Extension' => '1.3.0'])->assertOk();

        $this->me()->postJson("/api/tickets/{$this->ticket->id}/transitions", ['action' => 'start'])
            ->assertUnprocessable()->assertJsonPath('errors.attendance.0', 'Accept the work activity notice first. Sign in again to see it.');
    }

    public function test_nothing_starts_on_approved_leave_and_stopping_is_always_allowed(): void
    {
        $this->at('2026-11-16 11:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->me()->postJson("/api/tickets/{$this->ticket->id}/transitions", ['action' => 'start'])->assertOk();
        $this->me()->postJson("/api/tickets/{$this->ticket->id}/time/start")->assertCreated();
        $this->me()->postJson('/api/time/stop')->assertOk();
        $this->me()->postJson('/api/attendance/check-out')->assertOk();

        $leave = $this->me()->postJson('/api/attendance/leave', ['type' => 'casual', 'start_date' => '2026-11-18', 'end_date' => '2026-11-18', 'reason' => 'Family.'])->assertCreated()->json('request.id');
        $this->asAdmin()->postJson("/api/admin/attendance/leave/{$leave}/approve")->assertOk();
        $this->at('2026-11-18 11:00');
        $this->me()->postJson("/api/tickets/{$this->ticket->id}/time/start")->assertUnprocessable()->assertJsonPath('errors.attendance.0', 'You have approved leave on that day, so work cannot be recorded for it.');
    }

    public function test_a_long_day_is_kept_and_has_to_be_confirmed(): void
    {
        $this->at('2026-11-16 10:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk();

        $this->at('2026-11-16 23:00'); // used to be closed at 21:00 with nothing counted
        $this->me()->postJson('/api/attendance/check-out')->assertUnprocessable()->assertJsonValidationErrors('confirm_long_day');
        $this->assertNull($this->record('2026-11-16')->check_out_at);
        $this->me()->postJson('/api/attendance/check-out', ['confirm_long_day' => true])->assertOk()->assertJsonPath('record.worked_minutes', 780);
        $this->assertSame(['pending', 420], [$this->record('2026-11-16')->extra_status, $this->record('2026-11-16')->overtime_minutes]);

        // Left open until an hour before the next shift, it is closed with nothing counted.
        $this->at('2026-11-17 10:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at('2026-11-18 08:59');
        $this->me()->getJson('/api/attendance/today')->assertJsonPath('state', 'working');
        $this->at('2026-11-18 09:00');
        $this->me()->getJson('/api/attendance/today')->assertOk();
        $this->assertSame([true, 0, 'none'], [$this->record('2026-11-17')->auto_closed, $this->record('2026-11-17')->worked_minutes, $this->record('2026-11-17')->extra_status]);
    }

    public function test_checking_in_again_adds_to_the_day_without_counting_the_time_away(): void
    {
        $this->punch('2026-11-16 10:00', '2026-11-16 16:00');
        $this->at('2026-11-16 20:00');
        $this->me()->getJson('/api/attendance/today')->assertJsonPath('next_actions', ['check_in']);
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('state', 'working');
        $this->at('2026-11-16 22:00');
        $this->me()->postJson('/api/attendance/check-out')->assertOk()
            ->assertJsonPath('record.worked_minutes', 480)->assertJsonPath('record.break_minutes', 0)->assertJsonPath('record.breaks.0.away', true);

        $this->assertSame(1, AttendanceRecord::query()->count());
        $this->assertSame(120, $this->record('2026-11-16')->overtime_minutes);
    }

    public function test_overtime_and_sunday_work_are_separate_and_wait_for_approval(): void
    {
        Notification::fake();
        $this->punch('2026-11-16 10:00', '2026-11-16 18:00'); // Monday: 6 normal + 2 overtime
        $this->punch('2026-11-22 11:00', '2026-11-22 13:00'); // Sunday: 2 day-off
        $sunday = $this->record('2026-11-22');
        $this->assertSame(['present', 0, 'pending'], [$sunday->status, $sunday->overtime_minutes, $sunday->extra_status]);
        Notification::assertSentTo($this->u['admin'], AttendanceNotice::class);

        $this->at('2026-11-23 10:00');
        $week = '/api/attendance/days?from=2026-11-16&to=2026-11-22';
        $this->me()->getJson($week)->assertOk()->assertJsonPath('summary.normal_minutes', 360)->assertJsonPath('summary.target_minutes', 36 * 60)
            ->assertJsonPath('summary.extra_pending_minutes', 240)->assertJsonPath('summary.overtime_approved_minutes', 0)->assertJsonPath('summary.present', 1)->assertJsonPath('summary.day_off_days', 1);

        $rows = $this->asAdmin()->getJson('/api/admin/attendance/extra?status=pending')->assertOk()->assertJsonCount(2, 'extra')->json('extra');
        [$sun, $mon] = [$rows[0], $rows[1]];
        $this->assertSame(['day_off', 'overtime'], [$sun['kind'], $mon['kind']]);
        $this->postJson("/api/admin/attendance/extra/{$sun['id']}/approve")->assertOk();
        $this->postJson("/api/admin/attendance/extra/{$mon['id']}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/admin/attendance/extra/{$mon['id']}/reject", ['note' => 'Not agreed beforehand.'])->assertOk();
        $this->postJson("/api/admin/attendance/extra/{$mon['id']}/approve")->assertUnprocessable();

        // The target starts when the person did: first attendance on Monday 16 November leaves 13 working days that month.
        $this->assertSame(13 * 360, collect($this->getJson('/api/admin/attendance/report?from=2026-10-01&to=2026-11-30')->json('rows'))->firstWhere('employee.id', $this->u['employee']->id)['target_minutes']);
        $row = collect($this->getJson('/api/admin/attendance/report?from=2026-11-16&to=2026-11-22')->json('rows'))->firstWhere('employee.id', $this->u['employee']->id);
        $this->assertSame([360, 0, 120, 0], [$row['normal_minutes'], $row['overtime_approved_minutes'], $row['day_off_approved_minutes'], $row['extra_pending_minutes']]);

        // Changing the hours asks for a new decision.
        $this->putJson('/api/admin/attendance/records', ['user_id' => $this->u['employee']->id, 'work_date' => '2026-11-22', 'check_in' => '11:00', 'check_out' => '15:00', 'reason' => 'Stayed longer.'])->assertOk();
        $this->assertSame('pending', $this->record('2026-11-22')->extra_status);
    }

    public function test_times_entered_in_the_team_timezone_are_stored_as_the_real_moment(): void
    {
        config(['app.timezone' => 'UTC']);
        $stored = fn (string $date, string $column) => $this->record($date)->{$column}->setTimezone('Asia/Karachi')->format('H:i');

        // An administrator's edit.
        $this->at('2026-11-20 09:00');
        $this->asAdmin()->putJson('/api/admin/attendance/records', ['user_id' => $this->u['employee']->id, 'work_date' => '2026-11-16', 'check_in' => '10:00', 'check_out' => '16:00', 'reason' => 'Entered by hand.'])
            ->assertOk()->assertJsonPath('record.check_in_at', '2026-11-16T05:00:00+00:00')->assertJsonPath('record.is_late', false);
        $this->assertSame(['10:00', '16:00'], [$stored('2026-11-16', 'check_in_at'), $stored('2026-11-16', 'check_out_at')]);

        // An approved correction.
        $id = $this->me()->postJson('/api/attendance/corrections', ['work_date' => '2026-11-17', 'kind' => 'missed_day', 'check_in' => '10:05', 'check_out' => '16:05', 'reason' => 'Laptop failed.'])->assertCreated()->json('correction.id');
        $this->asAdmin()->postJson("/api/admin/attendance/corrections/{$id}/approve")->assertOk();
        $this->assertSame(['10:05', '16:05'], [$stored('2026-11-17', 'check_in_at'), $stored('2026-11-17', 'check_out_at')]);

        // A day closed automatically ends at the shift end.
        $this->at('2026-11-18 10:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at('2026-11-19 09:30');
        $this->me()->getJson('/api/attendance/today')->assertOk();
        $this->assertSame('17:00', $stored('2026-11-18', 'check_out_at'));
    }

    public function test_only_admins_decide_extra_hours(): void
    {
        $this->punch('2026-11-16 10:00', '2026-11-16 18:00');
        $id = $this->record('2026-11-16')->id;

        foreach (['employee', 'owner', 'client'] as $who) {
            $this->actingAs($this->u[$who]->fresh());
            $this->getJson('/api/admin/attendance/extra')->assertForbidden();
            $this->postJson("/api/admin/attendance/extra/{$id}/approve")->assertForbidden();
        }
        $this->assertSame('pending', $this->record('2026-11-16')->extra_status);
    }
}
