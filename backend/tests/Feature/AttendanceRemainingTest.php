<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceEvent;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\LeaveRequest;
use App\Models\TimeEntry;
use App\Notifications\AttendanceNotice;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** Network warning, retries and stale edits, working on a leave day, month close and the insights. */
class AttendanceRemainingTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-02 08:00');
        $this->buildFixture();
        Notification::fake();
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

    private function boss()
    {
        return $this->actingAs($this->u['admin']->fresh());
    }

    private function punch(string $in, string $out): void
    {
        $this->at($in);
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->at($out);
        $this->me()->postJson('/api/attendance/check-out')->assertOk();
    }

    public function test_removing_the_last_network_of_a_rule_needs_a_second_yes(): void
    {
        $group = AttendancePolicyGroup::query()->firstOrFail();
        $group->forceFill(['network_mode' => 'flag'])->save();
        $one = $group->networks()->create(['label' => 'Office', 'cidr' => '203.0.113.0/24']);
        $two = $group->networks()->create(['label' => 'VPN', 'cidr' => '198.51.100.0/24']);

        $this->boss()->deleteJson("/api/admin/attendance/access/networks/{$one->id}")->assertOk();
        $this->deleteJson("/api/admin/attendance/access/networks/{$two->id}")->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->deleteJson("/api/admin/attendance/access/networks/{$two->id}?confirm=1")->assertOk();
    }

    public function test_repeated_punches_stay_single_and_a_retried_check_out_asks_for_nothing(): void
    {
        $group = AttendancePolicyGroup::query()->firstOrFail();
        $group->forceFill(['require_day_note' => true])->save();
        AttendanceSetting::current()->update(['access_enabled' => true]);
        $this->at('2026-11-16 10:00');
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
        $this->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('repeated', true);
        $this->assertSame(1, AttendanceEvent::query()->where('action', 'check_in')->count());

        $this->at('2026-11-16 16:00');
        $this->postJson('/api/attendance/check-out')->assertJsonValidationErrors('day_note');
        $this->postJson('/api/attendance/check-out', ['day_note' => 'Finished the page.'])->assertOk();
        $this->postJson('/api/attendance/check-out')->assertOk()->assertJsonPath('repeated', true);
        $this->assertSame(1, AttendanceEvent::query()->where('action', 'check_out')->count());
    }

    public function test_an_old_correction_does_not_silently_replace_a_newer_admin_edit(): void
    {
        $this->punch('2026-11-16 10:00', '2026-11-16 15:00');
        $this->at('2026-11-17 10:00');
        $id = $this->me()->postJson('/api/attendance/corrections', ['work_date' => '2026-11-16', 'kind' => 'wrong_times', 'check_in' => '10:00', 'check_out' => '16:00', 'reason' => 'Stayed later.'])->assertCreated()->json('correction.id');
        $this->at('2026-11-17 11:00');
        $this->boss()->putJson('/api/admin/attendance/records', ['user_id' => $this->u['employee']->id, 'work_date' => '2026-11-16', 'check_in' => '10:00', 'check_out' => '17:00', 'reason' => 'Checked the logs.'])->assertOk();

        $this->postJson("/api/admin/attendance/corrections/{$id}/approve")->assertJsonValidationErrors('overwrite');
        $this->assertSame('pending', AttendanceCorrection::find($id)->status);
        $this->postJson("/api/admin/attendance/corrections/{$id}/approve", ['overwrite' => true])->assertOk();
    }

    public function test_changed_ticket_time_keeps_what_it_said_before(): void
    {
        $ticket = $this->makeTicket('owner', 'Flow', 4);
        $this->at('2026-11-16 12:00');
        $this->me()->postJson("/api/tickets/{$ticket->id}/transitions", ['action' => 'start'])->assertOk();
        $this->postJson("/api/tickets/{$ticket->id}/time", ['entry_date' => '2026-11-16', 'minutes' => 60])->assertCreated();
        $entry = TimeEntry::query()->sole();
        $this->patchJson("/api/time/{$entry->id}", ['minutes' => 90])->assertOk();
        $this->deleteJson("/api/time/{$entry->id}")->assertOk();

        $changes = DB::table('time_entry_changes')->orderBy('id')->get();
        $this->assertSame(['updated', 'deleted'], $changes->pluck('action')->all());
        $this->assertSame(60, json_decode($changes[0]->before, true)['minutes']);
        $this->boss()->getJson("/api/admin/attendance/employees/{$this->u['employee']->id}?month=2026-11")->assertOk()->assertJsonCount(2, 'time_changes');
    }

    public function test_working_on_a_leave_day_splits_the_leave_when_agreed(): void
    {
        $this->at('2026-11-13 11:00');
        $leave = $this->me()->postJson('/api/attendance/leave', ['type' => 'casual', 'start_date' => '2026-11-16', 'end_date' => '2026-11-18', 'reason' => 'Family.'])->assertCreated()->json('request.id');
        $this->boss()->postJson("/api/admin/attendance/leave/{$leave}/approve")->assertOk();

        $this->at('2026-11-17 10:00');
        $this->me()->getJson('/api/attendance/today')->assertJsonPath('leave.id', $leave)->assertJsonPath('next_actions', []);
        $this->postJson('/api/attendance/check-in')->assertUnprocessable();
        $this->postJson("/api/attendance/leave/{$leave}/work", ['note' => 'Urgent client work.'])->assertOk();
        $this->postJson("/api/attendance/leave/{$leave}/work", ['note' => 'Again.'])->assertUnprocessable();
        Notification::assertSentTo($this->u['admin'], AttendanceNotice::class);
        $this->me()->postJson('/api/attendance/check-in')->assertUnprocessable(); // nothing changes before the answer

        $this->boss()->postJson("/api/admin/attendance/leave/{$leave}/work/approve")->assertOk();
        $parts = LeaveRequest::query()->where('status', 'approved')->orderBy('start_date')->get()->map(fn ($l) => [$l->start_date->toDateString(), $l->end_date->toDateString(), $l->days])->all();
        $this->assertSame([['2026-11-16', '2026-11-16', 1.0], ['2026-11-18', '2026-11-18', 1.0]], $parts);
        $this->me()->postJson('/api/attendance/check-in')->assertOk();
    }

    public function test_a_closed_month_cannot_change_and_its_payroll_file_stays_the_same(): void
    {
        $this->punch('2026-11-16 10:00', '2026-11-16 18:00'); // 2 hours of overtime waiting
        $this->at('2026-11-30 11:00');
        $this->boss()->postJson('/api/admin/attendance/months/2026-11/close')->assertJsonValidationErrors('month'); // not over
        $this->at('2026-12-02 11:00');
        $this->boss()->postJson('/api/admin/attendance/months/2026-11/close')->assertJsonValidationErrors('month'); // overtime undecided
        $record = AttendanceRecord::query()->sole();
        $this->postJson("/api/admin/attendance/extra/{$record->id}/approve")->assertOk();
        $this->postJson('/api/admin/attendance/months/2026-11/close')->assertOk()->assertJsonPath('months.1.closed', true);

        $csv = $this->get('/api/admin/attendance/months/2026-11/export/csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Approved overtime hours', $csv);
        $this->assertStringStartsWith('%PDF', $this->get('/api/admin/attendance/months/2026-11/export/pdf')->assertOk()->getContent());

        $edit = ['user_id' => $this->u['employee']->id, 'work_date' => '2026-11-16', 'check_in' => '10:00', 'check_out' => '12:00', 'reason' => 'Late change.'];
        $this->putJson('/api/admin/attendance/records', $edit)->assertJsonValidationErrors('month');
        $this->deleteJson('/api/admin/attendance/records', ['user_id' => $this->u['employee']->id, 'work_date' => '2026-11-16', 'reason' => 'Remove it.'])->assertJsonValidationErrors('month');
        $this->postJson('/api/admin/attendance/holidays', ['date' => '2026-11-17', 'name' => 'Added late'])->assertJsonValidationErrors('month');
        $this->me()->postJson('/api/attendance/corrections', ['work_date' => '2026-11-17', 'kind' => 'missed_day', 'check_in' => '10:00', 'check_out' => '16:00', 'reason' => 'Forgot it.'])->assertJsonValidationErrors('month');
        $this->postJson('/api/attendance/leave', ['type' => 'casual', 'start_date' => '2026-11-27', 'end_date' => '2026-11-27', 'reason' => 'Late ask.'])->assertJsonValidationErrors('month');
        $this->me()->getJson('/api/admin/attendance/months')->assertForbidden();

        $this->boss()->postJson('/api/admin/attendance/months/2026-11/reopen', ['reason' => 'x'])->assertJsonValidationErrors('reason');
        $this->postJson('/api/admin/attendance/months/2026-11/reopen', ['reason' => 'A day was wrong.'])->assertOk()->assertJsonPath('months.1.closed', false);
        $this->get('/api/admin/attendance/months/2026-11/export/csv')->assertNotFound();
        $this->putJson('/api/admin/attendance/records', $edit)->assertOk();
    }

    public function test_insights_point_at_lateness_and_compare_attendance_with_ticket_time(): void
    {
        foreach (['2026-11-16', '2026-11-17', '2026-11-18'] as $date) {
            $this->punch("{$date} 11:00", "{$date} 16:00");
        }
        $this->at('2026-11-19 11:00');
        $data = $this->boss()->getJson('/api/admin/attendance/insights')->assertOk()->json();
        $mine = collect($data['alerts'])->where('employee.id', $this->u['employee']->id)->keyBy('kind');
        $this->assertSame(['2026-11-16', '2026-11-17', '2026-11-18'], $mine['late']['evidence']);
        $row = collect($data['comparison'])->firstWhere('employee.id', $this->u['employee']->id);
        $this->assertSame([900, 0, 0], [$row['worked_minutes'], $row['tracked_minutes'], $row['tracked_percent']]);
        $this->assertCount(8, $data['trends']);

        $this->artisan('attendance:digest')->assertSuccessful();
        Notification::assertSentTo($this->u['admin'], AttendanceNotice::class, fn (AttendanceNotice $n) => str_contains($n->payload['title'], 'Weekly attendance summary'));
        $this->me()->getJson('/api/admin/attendance/insights')->assertForbidden();
    }

    public function test_the_board_says_when_scheduled_jobs_are_not_running(): void
    {
        $this->boss()->getJson('/api/admin/attendance/overview')->assertJsonPath('scheduler.running', false);
        cache()->forever('scheduler:last_run', now()->toIso8601String());
        $this->getJson('/api/admin/attendance/overview')->assertJsonPath('scheduler.running', true);
    }
}
