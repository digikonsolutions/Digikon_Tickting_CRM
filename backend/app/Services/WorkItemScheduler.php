<?php

namespace App\Services;

use App\Models\TicketLoan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class WorkItemScheduler
{
    /**
     * Capacity rules from config, exposed to API payloads so clients never hardcode them.
     *
     * @return array{daily_hours: int|float, weekly_hours: int|float}
     */
    public static function capacity(): array
    {
        return [
            'daily_hours' => config('scheduling.daily_capacity_hours', 6),
            'weekly_hours' => config('scheduling.weekly_capacity_hours', 36),
        ];
    }

    /**
     * The scheduler's calendar for the employee's own screens: today in the app timezone (never the browser's or UTC),
     * the working weekdays and the hour limits, so the app hardcodes none of them.
     *
     * @return array{today: string, timezone: string, working_days: list<int>, daily_hours: int|float, weekly_hours: int|float}
     */
    public static function clock(): array
    {
        $timezone = (string) config('app.timezone');

        return [
            'today' => CarbonImmutable::now($timezone)->toDateString(),
            'timezone' => $timezone,
            'working_days' => array_values(config('scheduling.working_days', [1, 2, 3, 4, 5, 6])),
            ...self::capacity(),
        ];
    }

    private bool $holdLoans = false;

    /**
     * A copy that counts every lent hour as booked. By default a loan nobody has started gives way, because the booking
     * being made or looked at is the helper's own agency's; lending, and a person's own view of their time, do not.
     */
    public function holdingLoans(): static
    {
        $copy = clone $this;
        $copy->holdLoans = true;

        return $copy;
    }

    /**
     * Hours-per-day capacity in hundredths of an hour (config scheduling.daily_capacity_hours).
     */
    public static function dailyCapacityUnits(): int
    {
        return (int) round((float) config('scheduling.daily_capacity_hours', 6) * 100);
    }

    /**
     * @return list<array{work_date: string, units: int}>
     */
    public function plan(User $employee, CarbonImmutable $start, CarbonImmutable $due, int $requestedUnits): ?array
    {
        $bookedByDate = $this->bookedUnitsByDate($employee, $start, $due);
        $away = $this->awayUnits($employee, $start, $due);
        $plan = [];
        foreach ($this->eligibleDates($start, $due) as $workDate) {
            $bookedUnits = $bookedByDate[$workDate] ?? 0;
            $availableUnits = max(0, self::dailyCapacityUnits() - ($away[$workDate] ?? 0) - $bookedUnits);
            $allocatedUnits = min($availableUnits, $requestedUnits);

            if ($allocatedUnits > 0) {
                $plan[] = ['work_date' => $workDate, 'units' => $allocatedUnits];
                $requestedUnits -= $allocatedUnits;
            }

            if ($requestedUnits === 0) {
                return $plan;
            }
        }

        return null;
    }

    public function availableUnits(User $employee, CarbonImmutable $start, CarbonImmutable $due): int
    {
        $bookedByDate = $this->bookedUnitsByDate($employee, $start, $due);
        $away = $this->awayUnits($employee, $start, $due);
        $availableUnits = 0;
        foreach ($this->eligibleDates($start, $due) as $workDate) {
            $bookedUnits = $bookedByDate[$workDate] ?? 0;
            $availableUnits += max(0, self::dailyCapacityUnits() - ($away[$workDate] ?? 0) - $bookedUnits);
        }

        return $availableUnits;
    }

    /**
     * Per-day availability for an employee, using exactly the same rules as plan():
     * Sundays, configured non-working dates and today-after-cutoff are skipped, each
     * working day holds at most 6 h, bookings from ALL agencies count, and company holidays and approved leave take
     * their hours away (the reason says only that the day is unavailable, never why).
     *
     * @return list<array{date: string, available_hours: string, booked_hours: string, working_day: bool, reason: string|null}>
     */
    public function dailyAvailability(User $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $bookedByDate = $this->bookedUnitsByDate($employee, $from, $to);
        $context = $this->dateContext();
        $away = $this->awayUnits($employee, $from, $to);
        $days = [];

        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $workDate = $date->toDateString();
            $reason = $this->skipReason($date, $context);
            $bookedUnits = $bookedByDate[$workDate] ?? 0;
            $availableUnits = $reason === null ? max(0, self::dailyCapacityUnits() - ($away[$workDate] ?? 0) - $bookedUnits) : 0;
            $unavailable = $reason === null && ($away[$workDate] ?? 0) >= self::dailyCapacityUnits();

            $days[] = [
                'date' => $workDate,
                'available_hours' => self::unitsToHours($availableUnits),
                'booked_hours' => self::unitsToHours($bookedUnits),
                'working_day' => $reason === null,
                'reason' => $unavailable ? 'unavailable' : $reason,
            ];
        }

        return $days;
    }

    /** @return array<string, int> hours the person cannot be booked (holiday, approved leave), in units by date */
    public function awayUnits(User $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return app(TimeAway::class)->units($employee->id, $from, $to);
    }

    /**
     * @return list<string>
     */
    private function eligibleDates(CarbonImmutable $start, CarbonImmutable $due): array
    {
        $context = $this->dateContext();
        $dates = [];

        for ($date = $start; $date->lessThanOrEqualTo($due); $date = $date->addDay()) {
            if ($this->skipReason($date, $context) === null) {
                $dates[] = $date->toDateString();
            }
        }

        return $dates;
    }

    /**
     * @return array{non_working_dates: list<string>, today: string, before_cutoff: bool}
     */
    public function dateContext(): array
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $cutoff = (int) config('scheduling.today_cutoff_hour', 12);

        return [
            'non_working_dates' => config('scheduling.non_working_dates', []),
            'today' => $now->toDateString(),
            'before_cutoff' => $now->lessThan($now->startOfDay()->addHours($cutoff)),
        ];
    }

    /**
     * @param array{non_working_dates: list<string>, today: string, before_cutoff: bool} $context
     */
    public function skipReason(CarbonImmutable $date, array $context): ?string
    {
        $workDate = $date->toDateString();

        if (! in_array($date->dayOfWeekIso, config('scheduling.working_days', [1, 2, 3, 4, 5, 6]), true)) {
            return $date->dayOfWeek === CarbonImmutable::SUNDAY ? 'sunday' : 'non_working_day';
        }
        if (in_array($workDate, $context['non_working_dates'], true)) {
            return 'non_working_day';
        }
        if ($workDate === $context['today'] && ! $context['before_cutoff']) {
            return 'past_cutoff';
        }

        return null;
    }

    /**
     * @return array<string, int>
     */
    private function bookedUnitsByDate(User $employee, CarbonImmutable $start, CarbonImmutable $due): array
    {
        $booked = DB::table('work_item_allocations')
            ->join('work_items', 'work_items.id', '=', 'work_item_allocations.work_item_id')
            ->where('work_item_allocations.employee_id', $employee->id)
            ->whereDate('work_item_allocations.work_date', '>=', $start->toDateString())
            ->whereDate('work_item_allocations.work_date', '<=', $due->toDateString())
            ->whereNotIn('work_items.status', ['completed', 'cancelled'])
            ->selectRaw('DATE(work_item_allocations.work_date) AS work_date, SUM(work_item_allocations.hours) AS booked_hours')
            ->groupByRaw('DATE(work_item_allocations.work_date)')
            ->pluck('booked_hours', 'work_date')
            ->map(fn ($hours): int => (int) round((float) $hours * 100))
            ->all();

        if (! $this->holdLoans) {
            foreach (TicketLoan::yieldingUnits($employee->id, $start->toDateString(), $due->toDateString()) as $date => $units) {
                $booked[$date] = max(0, ($booked[$date] ?? 0) - $units);
            }
        }

        return $booked;
    }

    public static function unitsToHours(int $units): string
    {
        return number_format($units / 100, 2, '.', '');
    }
}
