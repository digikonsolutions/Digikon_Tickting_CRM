<?php

namespace App\Services\Attendance;

use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The rules that apply to one employee: the organisation's settings, overridden by the employee's own schedule, in the
 * employee's timezone. Everything that needs "which day is it for them" or "when does their shift start" asks this.
 */
final class AttendancePolicy
{
    /** @param list<int> $workdays ISO weekdays (1 = Monday … 7 = Sunday) */
    public function __construct(
        public readonly string $timezone,
        public readonly array $workdays,
        public readonly string $start,
        public readonly string $end,
        public readonly int $expected,
        public readonly int $grace,
        public readonly int $halfDay,
        public readonly int $breakAllowed,
        public readonly bool $overtimeEnabled,
        public readonly int $overtimeThreshold,
        public readonly int $autoCloseHours,
        public readonly bool $reminders,
        public readonly int $checkinReminder,
        public readonly int $checkoutReminder,
        public readonly int $correctionWindow,
        /** @var list<int>|null the working days that applied before `$workdaysSince` */
        public readonly ?array $previousWorkdays = null,
        public readonly ?string $workdaysSince = null,
    ) {}

    public static function for(User $user, ?AttendanceSetting $setting = null, ?AttendanceSchedule $schedule = null): self
    {
        $setting ??= AttendanceSetting::current();
        $schedule ??= AttendanceSchedule::query()->where('user_id', $user->id)->first();
        $user->loadMissing('employeeProfile');

        return new self(
            timezone: self::validTimezone($schedule?->timezone ?? $user->employeeProfile?->timezone ?? $setting->timezone),
            workdays: array_values(array_map('intval', $schedule?->workdays ?? $setting->workdays)),
            start: $schedule?->start_time ?? $setting->start_time,
            end: $schedule?->end_time ?? $setting->end_time,
            expected: (int) ($schedule?->expected_minutes ?? $setting->expected_minutes),
            grace: (int) ($schedule?->grace_minutes ?? $setting->grace_minutes),
            halfDay: (int) $setting->half_day_minutes,
            breakAllowed: (int) $setting->break_allowed_minutes,
            overtimeEnabled: (bool) $setting->overtime_enabled,
            overtimeThreshold: (int) $setting->overtime_threshold_minutes,
            autoCloseHours: (int) $setting->auto_close_hours,
            reminders: (bool) $setting->reminders_enabled,
            checkinReminder: (int) $setting->checkin_reminder_minutes,
            checkoutReminder: (int) $setting->checkout_reminder_minutes,
            correctionWindow: (int) $setting->correction_window_days,
            // Someone on their own working days is not affected by a change to the organisation's.
            previousWorkdays: $schedule?->workdays === null && $setting->previous_workdays ? array_values(array_map('intval', $setting->previous_workdays)) : null,
            workdaysSince: $setting->workdays_since?->toDateString(),
        );
    }

    public static function validTimezone(?string $timezone): string
    {
        $timezone = $timezone ?: config('attendance.defaults.timezone') ?: config('app.timezone');

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : (string) config('app.timezone');
    }

    /** Today (Y-m-d) in the team's working timezone, for things that are not about one person. */
    public static function teamToday(): string
    {
        return CarbonImmutable::now(self::validTimezone(AttendanceSetting::current()->timezone))->toDateString();
    }

    /** The employee's local calendar date (Y-m-d) at an instant. */
    public function localDate(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone($this->timezone)->toDateString();
    }

    public function today(): string
    {
        return $this->localDate(now());
    }

    /**
     * The day a punch belongs to. On a shift that runs past midnight, the hours before that shift ends still belong to
     * the day it started on, so someone arriving at 01:30 for a 22:00 shift is late for yesterday's shift.
     */
    public function workDate(CarbonInterface $at): string
    {
        $date = $this->localDate($at);
        $previous = CarbonImmutable::parse($date)->subDay()->toDateString();
        $overnight = $this->shiftEnd($previous)->toDateString() !== $previous;

        return $overnight && $at->getTimestamp() < $this->shiftEnd($previous)->getTimestamp() ? $previous : $date;
    }

    /** Dates before the last change of working days are judged by the days that applied then. */
    public function isWorkday(string $date): bool
    {
        $days = $this->previousWorkdays !== null && $this->workdaysSince !== null && $date < $this->workdaysSince ? $this->previousWorkdays : $this->workdays;

        return in_array(CarbonImmutable::parse($date, $this->timezone)->isoWeekday(), $days, true);
    }

    public function shiftStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse("{$date} {$this->start}", $this->timezone);
    }

    /** The shift end; a shift that ends at or before its start finishes the next day. */
    public function shiftEnd(string $date): CarbonImmutable
    {
        $end = CarbonImmutable::parse("{$date} {$this->end}", $this->timezone);

        return $end <= $this->shiftStart($date) ? $end->addDay() : $end;
    }

    /** A local date plus an "H:i" time as an instant. */
    public function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("{$date} {$time}", $this->timezone);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'timezone' => $this->timezone,
            'workdays' => $this->workdays,
            'start_time' => $this->start,
            'end_time' => $this->end,
            'expected_minutes' => $this->expected,
            'grace_minutes' => $this->grace,
            'half_day_minutes' => $this->halfDay,
            'break_allowed_minutes' => $this->breakAllowed,
            'overtime_enabled' => $this->overtimeEnabled,
            'overtime_threshold_minutes' => $this->overtimeThreshold,
            'auto_close_hours' => $this->autoCloseHours,
            'correction_window_days' => $this->correctionWindow,
        ];
    }
}
