<?php

namespace App\Services\Attendance;

use App\Enums\Role;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\ExtensionConnection;
use App\Services\MonitoringPolicy;
use Illuminate\Validation\ValidationException;

/**
 * Work needs attendance. An employee starts work (a ticket, a project or a timer) only while checked in, and adds time
 * by hand only for a day they have attendance on. Nothing starts on a day of approved leave. Where the company requires
 * the browser extension, starting also needs it connected. Other roles are not affected, and stopping or finishing work
 * is always allowed.
 */
final class WorkGate
{
    public function __construct(private AttendanceService $attendance, private ExtensionConnection $extension, private MonitoringPolicy $monitoring) {}

    private function applies(User $user): bool
    {
        return $user->role === Role::Employee && (bool) config('attendance.require_check_in_for_work', true);
    }

    /** For starting something now. */
    public function assertWorkingNow(User $user, string $field): void
    {
        $this->assertCheckedIn($user, $field);
        $this->assertExtension($user, $field);
    }

    private function assertCheckedIn(User $user, string $field): void
    {
        if (! $this->applies($user)) {
            return;
        }
        $policy = $this->attendance->policy($user);
        $this->attendance->closeStale($user, $policy);
        $this->assertNotOnLeave($user, $policy->workDate(now()), $field);
        if (! AttendanceRecord::query()->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->exists()) {
            $this->fail($field, 'Check in first. Work can only be started while you are checked in.');
        }
    }

    private function assertExtension(User $user, string $field): void
    {
        if ($user->role !== Role::Employee || ! $this->extension->required()) {
            return;
        }
        if (! $this->monitoring->hasConsented($user)) {
            $this->fail($field, 'Accept the work activity notice first. Sign in again to see it.');
        }
        if (! $this->extension->connected($user)) {
            $this->fail($field, 'Connect the Digikon browser extension first: on your computer, open Chrome or Edge with the extension installed, signed in to Digikon, wait half a minute and try again.');
        }
    }

    /** For time added by hand to a date. */
    public function assertAttended(User $user, string $date, string $field): void
    {
        if (! $this->applies($user)) {
            return;
        }
        $this->assertNotOnLeave($user, $date, $field);
        if (! AttendanceRecord::query()->where('user_id', $user->id)->whereDate('work_date', $date)->whereNotNull('check_in_at')->exists()) {
            $this->fail($field, "You have no attendance on {$date}. Check in first, or request an attendance correction for that day.");
        }
    }

    private function assertNotOnLeave(User $user, string $date, string $field): void
    {
        $leave = $this->attendance->leaveByDate($user, $date, $date)[$date] ?? null;
        if ($leave !== null && ! $leave['half_day']) {
            $this->fail($field, 'You have approved leave on that day, so work cannot be recorded for it.');
        }
    }

    private function fail(string $field, string $message): never
    {
        // "attendance" repeats the sentence so any screen can show it, whatever field it was about.
        throw ValidationException::withMessages([$field => $message, 'attendance' => $message]);
    }
}
