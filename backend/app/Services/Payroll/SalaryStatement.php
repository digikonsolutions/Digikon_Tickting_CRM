<?php

namespace App\Services\Payroll;

use App\Models\EmployeeLetterDetail;
use App\Models\User;
use App\Services\Attendance\AttendanceService;
use Carbon\CarbonImmutable;

/**
 * One month's salary from attendance, in the company's rules:
 *
 * - The month is the calendar month; someone who started in it is paid from their first day.
 * - Daily rate = monthly salary / the working days of the whole month (company holidays are paid working days).
 * - Deducted: days before the start (or after leaving), absences, half days, and unpaid leave. Paid leave and
 *   holidays are paid. Lateness is not deducted. A day without a check-out is not deducted, only listed.
 * - Approved overtime and day-off work are shown in hours and not paid.
 * - Income tax and other statutory deductions are not calculated.
 *
 * The salary is the monthly figure on the employee's Letters tab; without one there is no statement.
 */
final class SalaryStatement
{
    public function __construct(private AttendanceService $attendance) {}

    /** @return array{amount: float, currency: string}|null */
    public function salaryOf(User $employee): ?array
    {
        $details = EmployeeLetterDetail::query()->where('user_id', $employee->id)->first()?->details;
        $amount = (float) ($details['monthly_salary'] ?? 0);

        return $amount > 0 ? ['amount' => $amount, 'currency' => (string) ($details['currency'] ?? 'PKR')] : null;
    }

    /** @return array<string, mixed>|null `$asOf` limits the month to days that have happened */
    public function build(User $employee, string $month, ?string $asOf = null): ?array
    {
        $salary = $this->salaryOf($employee);
        $start = $this->attendance->startDate($employee);
        $from = CarbonImmutable::parse("{$month}-01")->toDateString();
        $to = CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        if ($salary === null || $start === null || $start > $to) {
            return null;
        }
        $policy = $this->attendance->policy($employee);
        $days = $this->attendance->days($employee, $from, $to);
        $cutoff = $asOf !== null && $asOf < $to ? $asOf : $to;

        $working = count(array_filter($days, fn (array $d): bool => $policy->isWorkday($d['date'])));
        $count = ['outside' => 0.0, 'absent' => 0.0, 'half' => 0.0, 'unpaid' => 0.0];
        $seen = ['present' => 0, 'late' => 0, 'paid_leave' => 0.0, 'holidays' => 0, 'worked_minutes' => 0, 'overtime_minutes' => 0, 'extra_pending_minutes' => 0];
        $incomplete = [];
        foreach ($days as $day) {
            $workday = $policy->isWorkday($day['date']);
            if (! $day['employed']) {
                $count['outside'] += $workday ? 1 : 0;

                continue;
            }
            if ($day['date'] > $cutoff) {
                continue;
            }
            $record = $day['record'];
            $leave = $day['leave'];
            $counts = $workday && $day['holiday'] === null;
            $seen['holidays'] += $workday && $day['holiday'] !== null ? 1 : 0;
            if ($record !== null) {
                $seen['present'] += 1;
                $seen['late'] += $record['is_late'] ? 1 : 0;
                $seen['worked_minutes'] += $record['worked_minutes'];
                $seen[$record['extra_status'] === 'approved' ? 'overtime_minutes' : 'extra_pending_minutes'] += in_array($record['extra_status'], ['approved', 'pending'], true) ? $record['extra_minutes'] : 0;
            }
            if ($leave !== null && $counts) {
                $part = $leave['half_day'] ? 0.5 : 1.0;
                if ($leave['type'] === 'unpaid') {
                    $count['unpaid'] += $part;
                } else {
                    $seen['paid_leave'] += $part;
                }
                // Half a day of leave and no attendance: the other half was missed.
                if ($leave['half_day'] && $record === null && $day['date'] < $policy->today()) {
                    $count['absent'] += 0.5;
                }

                continue;
            }
            if ($day['status'] === 'absent') {
                $count['absent'] += 1;
            } elseif ($day['status'] === 'half_day') {
                $count['half'] += 0.5;
            } elseif ($day['status'] === 'incomplete') {
                $incomplete[] = $day['date'];
            }
        }

        $rate = $working > 0 ? $salary['amount'] / $working : 0.0;
        $labels = ['outside' => 'Working days outside your employment', 'absent' => 'Absent', 'half' => 'Half days', 'unpaid' => 'Unpaid leave'];
        $lines = [];
        foreach ($count as $key => $number) {
            if ($number > 0) {
                $lines[] = ['key' => $key, 'label' => $labels[$key], 'days' => $number, 'amount' => round($number * $rate, 2)];
            }
        }
        $deducted = round(array_sum(array_column($lines, 'amount')), 2);
        // Nothing earned means exactly zero, whatever the rounding of the daily rate says.
        $net = $count['outside'] >= $working ? 0.0 : max(0.0, round($salary['amount'] - $deducted, 2));

        return [
            'month' => $month, 'currency' => $salary['currency'], 'monthly_salary' => $salary['amount'],
            'working_days' => $working, 'daily_rate' => round($rate, 2),
            'period' => ['from' => max($from, $start), 'to' => $cutoff],
            'complete' => $cutoff === $to,
            'deductions' => $lines, 'total_deductions' => $deducted, 'net' => $net,
            'attendance' => $seen, 'incomplete_days' => $incomplete,
        ];
    }
}
