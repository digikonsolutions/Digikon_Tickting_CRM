<?php

namespace App\Services;

use App\Models\AttendanceHoliday;
use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;

/**
 * Time a person cannot be booked: company holidays and approved leave. A holiday or a day of leave holds nothing,
 * half a day of leave takes half. Only the hours are handed out, never the leave type or the reason.
 */
class TimeAway
{
    /**
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, array{units: int, why: 'holiday'|'leave'|'half_leave'}>> by employee, then date
     */
    public function forMany(array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $day = WorkItemScheduler::dailyCapacityUnits();
        $first = $from->toDateString();
        $last = $to->toDateString();

        $holidays = AttendanceHoliday::query()->whereDate('date', '>=', $first)->whereDate('date', '<=', $last)->get()
            ->map(fn (AttendanceHoliday $holiday): string => $holiday->date->toDateString())->all();
        $leave = LeaveRequest::query()->whereIn('user_id', $employeeIds)->where('status', 'approved')
            ->whereDate('start_date', '<=', $last)->whereDate('end_date', '>=', $first)->get()->groupBy('user_id');

        $away = [];
        foreach ($employeeIds as $id) {
            $days = [];
            foreach ($leave->get($id, []) as $request) {
                $date = CarbonImmutable::parse(max($request->start_date->toDateString(), $first));
                $end = min($request->end_date->toDateString(), $last);
                for (; $date->toDateString() <= $end; $date = $date->addDay()) {
                    $units = ($days[$date->toDateString()]['units'] ?? 0) + ($request->half_day ? intdiv($day, 2) : $day);
                    $days[$date->toDateString()] = ['units' => min($units, $day), 'why' => $units >= $day ? 'leave' : 'half_leave'];
                }
            }
            foreach ($holidays as $date) {
                $days[$date] = ['units' => $day, 'why' => 'holiday'];
            }
            $away[$id] = $days;
        }

        return $away;
    }

    /** @return array<string, int> units one person cannot be booked, by date */
    public function units(int $employeeId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn (array $day): int => $day['units'], $this->forMany([$employeeId], $from, $to)[$employeeId]);
    }
}
