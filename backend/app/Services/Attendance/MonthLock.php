<?php

namespace App\Services\Attendance;

use App\Models\AttendanceMonthClose;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** The one question every change to attendance asks: is that month closed? */
final class MonthLock
{
    /** Refuses a change when any month between the two dates is closed. */
    public static function assertOpen(string $from, ?string $to = null, string $field = 'work_date'): void
    {
        $month = CarbonImmutable::parse($from)->format('Y-m');
        $last = CarbonImmutable::parse($to ?? $from)->format('Y-m');
        $closed = AttendanceMonthClose::query()->whereNotNull('closed_at')->whereBetween('month', [$month, $last])->orderBy('month')->value('month');
        if ($closed !== null) {
            $name = CarbonImmutable::parse("{$closed}-01")->format('F Y');
            $message = "{$name} is closed for payroll. An administrator has to reopen it first.";
            throw ValidationException::withMessages([$field => $message, 'month' => $message]);
        }
    }
}
