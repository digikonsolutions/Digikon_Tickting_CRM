<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\Attendance\AttendanceService;
use Illuminate\Console\Command;

/**
 * Closes attendance days that were never checked out of: once the scheduled shift end plus the auto-close window has
 * passed, the day is closed at the shift end, marked incomplete, and the employee is told to request a correction.
 */
class CloseStaleAttendance extends Command
{
    protected $signature = 'attendance:close-stale';

    protected $description = 'Close attendance days that were left open after the shift and the auto-close window';

    public function handle(AttendanceService $attendance): int
    {
        $closed = 0;
        $ids = AttendanceRecord::query()->whereNotNull('check_in_at')->whereNull('check_out_at')->distinct()->pluck('user_id');
        User::query()->whereIn('id', $ids)->where('role', Role::Employee->value)->each(function (User $user) use ($attendance, &$closed): void {
            $closed += $attendance->closeStale($user);
        });
        $this->info("Closed: {$closed}");

        return self::SUCCESS;
    }
}
