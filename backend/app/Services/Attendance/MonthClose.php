<?php

namespace App\Services\Attendance;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceMonthClose;
use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a month for payroll. A month can be closed once it has ended and nothing in it is still undecided; the figures
 * are stored at that moment and exports come from the stored figures. Reopening needs a reason and is logged.
 */
class MonthClose
{
    public function __construct(private AttendanceService $attendance, private AttendanceAdminService $admin, private \App\Services\Payroll\SalaryInvoices $invoices) {}

    /** What still stands in the way of closing, in words. @return list<string> */
    public function blockers(string $month): array
    {
        [$from, $to] = $this->range($month);
        $today = CarbonImmutable::now(AttendancePolicy::validTimezone(\App\Models\AttendanceSetting::current()->timezone));
        $found = [];
        if ($month >= $today->format('Y-m')) {
            $found[] = 'The month has not ended yet.';
        }
        $counts = [
            'day(s) without a check-out' => AttendanceRecord::query()->whereBetween('work_date', [$from, $to])->whereNotNull('check_in_at')->whereNull('check_out_at')->count(),
            'correction request(s) waiting' => AttendanceCorrection::query()->where('status', 'pending')->whereBetween('work_date', [$from, $to])->count(),
            'leave request(s) waiting' => LeaveRequest::query()->where('start_date', '<=', $to)->where('end_date', '>=', $from)
                ->where(fn ($q) => $q->where('status', 'pending')->orWhereNotNull('work_date_requested'))->count(),
            'extra hours waiting for approval' => AttendanceRecord::query()->whereBetween('work_date', [$from, $to])->where('extra_status', 'pending')->count(),
        ];
        foreach ($counts as $label => $count) {
            if ($count > 0) {
                $found[] = "{$count} {$label}.";
            }
        }

        return $found;
    }

    public function close(string $month, User $admin): AttendanceMonthClose
    {
        // Days left open long ago are closed first, so they do not block for no reason.
        foreach ($this->admin->employees() as $employee) {
            $this->attendance->closeStale($employee);
        }
        $blockers = $this->blockers($month);
        if ($blockers !== []) {
            throw ValidationException::withMessages(['month' => implode(' ', $blockers)]);
        }
        if (AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->exists()) {
            throw ValidationException::withMessages(['month' => 'This month is already closed.']);
        }
        $rows = $this->figures($month);

        $close = DB::transaction(function () use ($month, $admin, $rows): AttendanceMonthClose {
            $close = AttendanceMonthClose::query()->updateOrCreate(['month' => $month], ['closed_by' => $admin->id, 'closed_at' => now(), 'rows' => $rows]);
            $this->log($admin, 'month_closed', "Month {$month} closed with ".count($rows).' employee(s)');

            return $close;
        });
        // The month cannot change any more, so the salary invoices can be issued.
        $this->invoices->issue($month, $admin);

        return $close;
    }

    public function reopen(string $month, User $admin, string $reason): AttendanceMonthClose
    {
        $close = AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->first();
        if ($close === null) {
            throw ValidationException::withMessages(['month' => 'This month is not closed.']);
        }
        DB::transaction(function () use ($close, $admin, $reason, $month): void {
            $close->update(['closed_at' => null, 'reopened_by' => $admin->id, 'reopened_at' => now(), 'reopen_reason' => $reason]);
            $this->invoices->void($month);
            $this->log($admin, 'month_reopened', "Month {$month} reopened: {$reason}");
        });

        return $close->fresh();
    }

    /** One row per employee, with paid and unpaid leave counted by type. @return list<array<string, mixed>> */
    private function figures(string $month): array
    {
        [$from, $to] = $this->range($month);
        $report = $this->admin->report($from, $to);

        return collect($report['rows'])->map(function (array $row) use ($from, $to): array {
            $employee = User::query()->findOrFail($row['employee']['id']);
            $policy = $this->attendance->policy($employee);
            $leave = [];
            foreach ($this->attendance->days($employee, $from, $to) as $day) {
                if ($day['leave'] !== null && $day['holiday'] === null && $policy->isWorkday($day['date'])) {
                    $leave[$day['leave']['type']] = ($leave[$day['leave']['type']] ?? 0) + ($day['leave']['half_day'] ? 0.5 : 1);
                }
            }

            return $row + ['leave_by_type' => $leave];
        })->values()->all();
    }

    /** The columns of the payroll file. Hours are decimal. @return array{0: list<string>, 1: list<list<string|int|float>>} */
    public function table(AttendanceMonthClose $close): array
    {
        $types = (array) config('attendance.leave_types');
        $hours = fn ($minutes): float => round(((int) $minutes) / 60, 2);
        $head = ['Employee', 'Email', 'Scheduled days', 'Present', 'Absent', 'Late', 'Half days', 'Incomplete'];
        foreach ($types as $meta) {
            $head[] = $meta['label'].' (days)';
        }
        $head = [...$head, 'Holidays', 'Normal hours', 'Approved overtime hours', 'Approved day-off hours', 'Target hours'];
        $body = [];
        foreach ($close->rows ?? [] as $row) {
            $line = [$row['employee']['name'], $row['employee']['email'], $row['scheduled_days'], $row['present'], $row['absent'], $row['late'], $row['half_day'], $row['incomplete']];
            foreach (array_keys($types) as $type) {
                $line[] = $row['leave_by_type'][$type] ?? 0;
            }
            $body[] = [...$line, $row['holidays'], $hours($row['normal_minutes']), $hours($row['overtime_approved_minutes']), $hours($row['day_off_approved_minutes']), $hours($row['target_minutes'])];
        }

        return [$head, $body];
    }

    public function pdf(AttendanceMonthClose $close): string
    {
        [$head, $body] = $this->table($close);
        $cell = fn (string $tag, $value): string => "<{$tag}>".e((string) $value)."</{$tag}>";
        $rows = '';
        foreach ($body as $line) {
            $rows .= '<tr>'.implode('', array_map(fn ($v) => $cell('td', $v), $line)).'</tr>';
        }
        $title = 'Attendance '.CarbonImmutable::parse("{$close->month}-01")->format('F Y');
        $html = '<style>body{font-family:DejaVu Sans,sans-serif;font-size:8px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:3px;text-align:left}th{background:#eee}</style>'
            .'<h2>'.e($title).'</h2><p>Closed on '.e($close->closed_at?->format('d M Y H:i') ?? '').' (UTC)</p><table><thead><tr>'
            .implode('', array_map(fn ($v) => $cell('th', $v), $head)).'</tr></thead><tbody>'.$rows.'</tbody></table>';
        $pdf = new Dompdf;
        $pdf->loadHtml($html);
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return (string) $pdf->output();
    }

    /** @return array{0: string, 1: string} */
    private function range(string $month): array
    {
        $from = CarbonImmutable::parse("{$month}-01");

        return [$from->toDateString(), $from->endOfMonth()->toDateString()];
    }

    private function log(User $admin, string $action, string $summary): void
    {
        DB::table('attendance_access_audits')->insert(['actor_id' => $admin->id, 'action' => $action, 'summary' => mb_substr($summary, 0, 300), 'created_at' => now()]);
    }
}
