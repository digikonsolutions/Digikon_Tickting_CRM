<?php

namespace App\Services\Attendance;

use App\Enums\Role;
use App\Models\AttendanceEvent;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\User;
use App\Services\ExtensionConnection;
use App\Services\MonitoringPolicy;
use Illuminate\Validation\ValidationException;

/**
 * Work needs attendance. An employee starts work (a ticket, a project or a timer) only while checked in, and adds time
 * by hand only for a day they have attendance on. Nothing starts on a day of approved leave. Where the company requires
 * the browser extension, starting also needs it connected. Where the policy group requires a verified work computer, work can
 * only be started from the computer and browser that were verified at check-in. Other roles are not affected, and stopping or
 * finishing work is always allowed.
 */
final class WorkGate
{
    public function __construct(private AttendanceService $attendance, private ExtensionConnection $extension, private MonitoringPolicy $monitoring, private WorkSessions $sessions, private PhoneVerifier $phones) {}

    private function applies(User $user): bool
    {
        return $user->role === Role::Employee && (bool) config('attendance.require_check_in_for_work', true);
    }

    /** For starting something now. */
    public function assertWorkingNow(User $user, string $field): void
    {
        $this->assertCheckedIn($user, $field);
        $this->assertWorkComputer($user, $field);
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

    /**
     * Work can only be started from the verified work computer. With the rule on "block" there is no way round it except an
     * administrator's exemption; with "flag" the start is allowed but marked for review.
     */
    private function assertWorkComputer(User $user, string $field): void
    {
        if (! $this->applies($user) || ! AttendanceSetting::current()->access_enabled) {
            return;
        }
        $group = AttendancePolicyGroup::forUser($user);
        $mode = $group->computer_mode ?? 'off';
        if ($mode === 'off' || $this->phones->exemption($user, 'computer') !== null) {
            return;
        }
        if ($this->sessions->current($user, request()) !== null) {
            return;
        }
        if ($mode === 'block') {
            $this->fail($field, match ($this->phones->status($user, 'computer')) {
                'none' => 'Register your work computer first (Attendance, My work computer). Work can only be started from a registered computer.',
                'pending' => 'Your work computer is waiting for an administrator to approve it. Work can only be started from an approved computer.',
                default => 'Work can only be started from your registered work computer. Check in on that computer, or verify it on the Attendance page, then try again.',
            });
        }
        // "flag" and "reason": allowed now, but shown to an administrator (once in a few hours, so a busy day does not flood the list).
        $recent = AttendanceEvent::query()->where('user_id', $user->id)->where('action', 'start_work')->where('created_at', '>=', now()->subHours(6))->exists();
        if (! $recent) {
            AttendanceEvent::query()->create([
                'user_id' => $user->id, 'group_id' => $group->id, 'action' => 'start_work', 'outcome' => 'accepted', 'ip' => AccessGuard::clientIp(request()),
                'computer_verification' => 'unverified', 'review_status' => 'pending',
            ]);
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
