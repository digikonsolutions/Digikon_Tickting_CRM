<?php

namespace App\Services\Team;

use App\Models\AttendanceHoliday;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\LeaveRequest;
use App\Services\Attendance\AttendancePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How many hours of work a person can take in the coming week. Every load percentage in Team tasks asks here.
 *
 * Weekly hours, less the share of their working days in the next seven days (today included) that are company holidays
 * or approved leave; a half day counts half. Only the number of days leaves this class: never the kind of leave or why.
 */
class TeamCapacity
{
    public const DEFAULT_HOURS = 36;

    public const DAYS = 7;

    /**
     * @param  iterable<int>  $userIds
     * @return array<int, array{weekly: float, capacity: float, days_off: float, today: float}> keyed by user id; today: the hours they can work today (0 on a day off)
     */
    public function for(iterable $userIds): array
    {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $weekly = DB::table('employee_profiles')->whereIn('user_id', $ids)->pluck('weekly_capacity_hours', 'user_id');
        $setting = AttendanceSetting::current();
        $schedules = AttendanceSchedule::query()->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $from = CarbonImmutable::parse(AttendancePolicy::teamToday());
        $dates = collect(range(0, self::DAYS - 1))->map(fn (int $i): string => $from->addDays($i)->toDateString());
        $holidays = AttendanceHoliday::query()->whereDate('date', '>=', $dates->first())->whereDate('date', '<=', $dates->last())->get()
            ->map(fn (AttendanceHoliday $day): string => $day->date->toDateString())->flip();
        $leave = LeaveRequest::query()->whereIn('user_id', $ids)->where('status', 'approved')
            ->whereDate('start_date', '<=', $dates->last())->whereDate('end_date', '>=', $dates->first())->get()->groupBy('user_id');

        return $ids->mapWithKeys(function (int $id) use ($weekly, $setting, $schedules, $dates, $holidays, $leave): array {
            $hours = (float) ($weekly[$id] ?? self::DEFAULT_HOURS);
            $workdays = array_map('intval', $schedules->get($id)?->workdays ?? $setting->workdays);
            $working = $dates->filter(fn (string $date): bool => in_array(CarbonImmutable::parse($date)->isoWeekday(), $workdays, true));
            if ($working->isEmpty()) {
                return [$id => ['weekly' => $hours, 'capacity' => $hours, 'days_off' => 0.0, 'today' => round($hours / self::DAYS, 1)]];
            }
            $offOn = function (string $date) use ($id, $holidays, $leave): float {
                if ($holidays->has($date)) {
                    return 1.0;
                }
                $away = ($leave[$id] ?? collect())->filter(fn (LeaveRequest $request): bool => $request->start_date->toDateString() <= $date && $request->end_date->toDateString() >= $date)
                    ->sum(fn (LeaveRequest $request): float => $request->half_day ? 0.5 : 1.0);

                return min(1.0, (float) $away);
            };
            $off = $working->sum($offOn);
            $today = $dates->first();
            // One working day is the week's hours shared over the working days; a half day of leave halves it.
            $todayHours = $working->contains($today) ? round($hours / $working->count() * (1 - $offOn($today)), 1) : 0.0;

            return [$id => ['weekly' => $hours, 'capacity' => round($hours * (1 - $off / $working->count()), 1), 'days_off' => (float) $off, 'today' => $todayHours]];
        })->all();
    }
}
