<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceNotifier;
use App\Services\Attendance\AttendancePolicy;
use Illuminate\Console\Command;

/**
 * Two reminders, each sent once: "you have not checked in" a little after the shift starts, and "you are still checked in"
 * a little after it ends. Nothing is sent on weekly offs, holidays or approved leave, or for employees who switched
 * the reminders off in their notification settings (the preference decides delivery).
 */
class SendAttendanceReminders extends Command
{
    protected $signature = 'attendance:remind';

    protected $description = 'Remind employees to check in and to check out';

    public function handle(AttendanceNotifier $notifier): int
    {
        $setting = AttendanceSetting::current();
        if (! $setting->reminders_enabled) {
            return self::SUCCESS;
        }
        $schedules = AttendanceSchedule::query()->get()->keyBy('user_id');
        $sent = 0;

        User::query()->with('employeeProfile')->where('role', Role::Employee->value)->where('is_active', true)->each(function (User $user) use ($setting, $schedules, $notifier, &$sent): void {
            $policy = AttendancePolicy::for($user, $setting, $schedules->get($user->id));
            $date = $policy->today();
            $now = now()->getTimestamp();
            $record = AttendanceRecord::query()->where('user_id', $user->id)->where('work_date', $date)->first();

            // Check-in: a working day, not on leave, no check-in yet, the shift started a while ago and has not ended.
            $off = AttendanceHoliday::query()->whereDate('date', $date)->exists()
                || ! $policy->isWorkday($date)
                || LeaveRequest::query()->where('user_id', $user->id)->where('status', 'approved')->where('half_day', false)->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists();
            if (! $off && $record === null
                && $now >= $policy->shiftStart($date)->getTimestamp() + $policy->checkinReminder * 60
                && $now < $policy->shiftEnd($date)->getTimestamp()) {
                $sent += (int) $notifier->employee($user, 'checkin_reminder', 'Time to check in', 'Your shift started at '.$policy->start.' and you have not checked in yet.', "checkin-reminder:{$user->id}:{$date}");
            }

            // Check-out: still open well after the shift ended.
            $open = AttendanceRecord::query()->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->orderByDesc('work_date')->first();
            if ($open !== null && $now >= $policy->shiftEnd($open->work_date->toDateString())->getTimestamp() + $policy->checkoutReminder * 60) {
                $sent += (int) $notifier->employee($user, 'checkout_reminder', 'Are you still working?', 'Your shift ended at '.$policy->end.' and you are still checked in. Check out when you are done.', "checkout-reminder:{$open->id}");
            }
        });

        $this->info("Reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
