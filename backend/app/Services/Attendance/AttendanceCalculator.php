<?php

namespace App\Services\Attendance;

use Carbon\CarbonInterface;

/**
 * The one place attendance numbers are worked out, so every screen and report agrees.
 *
 * - attendance duration (`span`)  = check-out − check-in
 * - working time (`worked`)       = span − breaks
 * - tracked time on tickets       = not here: it never changes attendance
 */
final class AttendanceCalculator
{
    /** Whole minutes from one instant to another, never negative. */
    public static function minutes(CarbonInterface $from, CarbonInterface $to): int
    {
        return max(0, intdiv($to->getTimestamp() - $from->getTimestamp(), 60));
    }

    /**
     * @param  iterable<object{started_at: CarbonInterface, ended_at: CarbonInterface|null}>  $breaks
     * @return array{span_minutes: int, break_minutes: int, worked_minutes: int, is_late: bool, late_minutes: int, overtime_minutes: int}
     */
    public static function metrics(AttendancePolicy $policy, CarbonInterface $in, ?CarbonInterface $out, iterable $breaks, CarbonInterface $now, ?string $workDate = null): array
    {
        $end = $out ?? $now;
        if ($end->getTimestamp() < $in->getTimestamp()) {
            $end = $in;
        }

        $break = 0;
        $away = 0; // between checking out and checking in again the same day
        foreach ($breaks as $item) {
            $from = $item->started_at->getTimestamp() < $in->getTimestamp() ? $in : $item->started_at;
            $to = $item->ended_at ?? $end;
            $to = $to->getTimestamp() > $end->getTimestamp() ? $end : $to;
            if (($item->source ?? null) === 'gap') {
                $away += self::minutes($from, $to);
            } else {
                $break += self::minutes($from, $to);
            }
        }

        $span = self::minutes($in, $end);
        $worked = max(0, $span - $break - $away);

        $date = $workDate ?? $policy->workDate($in);
        $start = $policy->shiftStart($date);
        // Nobody is late on a day they were not scheduled to work.
        $isLate = $policy->isWorkday($date) && $in->getTimestamp() > $start->getTimestamp() + $policy->grace * 60;
        $late = $isLate ? self::minutes($start, $in) : 0;

        $overtime = $policy->overtimeEnabled && $worked > $policy->expected + $policy->overtimeThreshold
            ? $worked - $policy->expected
            : 0;

        return [
            'span_minutes' => $span,
            'break_minutes' => $break,
            'worked_minutes' => $worked,
            'is_late' => $isLate,
            'late_minutes' => $late,
            'overtime_minutes' => $overtime,
        ];
    }

    /** Priority: incomplete > half day > late > present. A day still open is only present or late. */
    public static function status(AttendancePolicy $policy, int $worked, bool $isLate, bool $closed, bool $autoClosed): string
    {
        if ($autoClosed) {
            return 'incomplete';
        }
        if (! $closed) {
            return $isLate ? 'late' : 'present';
        }
        if ($worked < $policy->halfDay) {
            return 'half_day';
        }

        return $isLate ? 'late' : 'present';
    }
}
