<?php

namespace App\Services\Payroll;

use App\Enums\Role;
use App\Models\AttendanceMonthClose;
use App\Models\AuditLog;
use App\Models\SalaryInvoice;
use App\Models\User;
use App\Notifications\DocumentNotice;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;

/** Issues the salary invoices of a closed month, voids them when it reopens, and prints them. */
final class SalaryInvoices
{
    public function __construct(private SalaryStatement $statements) {}

    /**
     * Absences and not one check-in: more likely attendance was never recorded than a whole month was missed, so a
     * person looks at it before an invoice goes out. A month of approved leave has no absences and is not held.
     *
     * @param  array<string, mixed>  $statement
     */
    public function needsReview(array $statement): bool
    {
        return $statement['attendance']['present'] === 0 && in_array('absent', array_column($statement['deductions'], 'key'), true);
    }

    /**
     * Issues what is missing for a closed month. Invoices that need review are issued only for the ids in `$reviewed`.
     *
     * @param  list<int>  $reviewed
     * @return array{issued: int, without_salary: list<string>}
     */
    public function issue(string $month, User $admin, array $reviewed = []): array
    {
        $issued = 0;
        $without = [];
        $closed = AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->first();
        foreach (collect($closed?->rows ?? [])->pluck('employee.id') as $id) {
            $employee = User::query()->where('role', Role::Employee->value)->find($id);
            if ($employee === null || SalaryInvoice::query()->where('user_id', $employee->id)->where('month', $month)->whereNull('voided_at')->exists()) {
                continue;
            }
            $data = $this->statements->build($employee, $month);
            if ($data === null) {
                if ($this->statements->salaryOf($employee) === null) {
                    $without[] = $employee->name;
                }

                continue;
            }
            $held = $this->needsReview($data);
            if ($held && ! in_array($employee->id, $reviewed, true)) {
                continue;
            }
            $invoice = DB::transaction(function () use ($employee, $month, $admin, $data, $held): ?SalaryInvoice {
                // Holding the closed month's row makes a second request, or a reopen, wait until this invoice is
                // saved. Both checks are repeated here because either may have happened since the figures were read.
                $stillClosed = AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->lockForUpdate()->first();
                if ($stillClosed === null || SalaryInvoice::query()->where('user_id', $employee->id)->where('month', $month)->whereNull('voided_at')->exists()) {
                    return null;
                }
                $revision = (int) SalaryInvoice::query()->where('user_id', $employee->id)->where('month', $month)->max('revision') + 1;
                $number = 'DK-'.str_replace('-', '', $month).'-'.str_pad((string) $employee->id, 4, '0', STR_PAD_LEFT).($revision > 1 ? "-R{$revision}" : '');

                $invoice = SalaryInvoice::create([
                    'user_id' => $employee->id, 'month' => $month, 'revision' => $revision, 'number' => $number,
                    'data' => $data + ['employee' => $this->person($employee)], 'issued_by' => $admin->id, 'issued_at' => now(),
                ]);
                AuditLog::record($admin, $held ? 'released_held_invoice' : 'issued_salary_invoice', $invoice);

                return $invoice;
            });
            if ($invoice === null) {
                continue;
            }
            $issued++;
            // The message names the month only: never an amount.
            rescue(fn () => $employee->notifyNow(new DocumentNotice([
                'title' => 'Your salary invoice is ready', 'body' => 'Salary invoice '.$invoice->number.' for '.CarbonImmutable::parse("{$month}-01")->format('F Y'),
                'url_path' => '/my-work/documents', 'action_text' => 'Open pay and documents',
            ])));
        }

        return ['issued' => $issued, 'without_salary' => $without];
    }

    /** The month is open again, so its invoices no longer stand. */
    public function void(string $month): void
    {
        SalaryInvoice::query()->where('month', $month)->whereNull('voided_at')->update(['voided_at' => now()]);
    }

    /** @return array<string, mixed> */
    public function summary(SalaryInvoice $invoice): array
    {
        return [
            'id' => $invoice->id, 'number' => $invoice->number, 'month' => $invoice->month, 'issued_at' => $invoice->issued_at?->toIso8601String(),
            'statement' => collect($invoice->data)->except('employee')->all(),
        ];
    }

    public function pdf(SalaryInvoice $invoice): string
    {
        $pdf = new Dompdf;
        $pdf->loadHtml($this->html($invoice));
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }

    /** The printed page. A cancelled invoice says so across the top, so an old figure cannot pass as current. */
    public function html(SalaryInvoice $invoice): string
    {
        $d = $invoice->data;
        $company = (array) config('letters.company');
        $money = fn (float $v): string => e($d['currency'].' '.number_format($v, 2));
        $date = fn (string $v): string => e(CarbonImmutable::parse($v)->format('d M Y'));
        $hours = fn (int $minutes): string => intdiv($minutes, 60).'h '.($minutes % 60).'m';
        $row = fn (string $label, string $value, string $class = ''): string => "<tr class=\"{$class}\"><td>{$label}</td><td class=\"r\">{$value}</td></tr>";

        $lines = $row('Monthly salary ('.$d['working_days'].' working days, '.$money((float) $d['daily_rate']).' a day)', $money((float) $d['monthly_salary']));
        foreach ($d['deductions'] as $line) {
            $lines .= $row(e($line['label']).' ('.rtrim(rtrim(number_format($line['days'], 1), '0'), '.').' day(s))', '- '.$money((float) $line['amount']));
        }
        $lines .= $row('Net salary', $money((float) $d['net']), 'total');

        $a = $d['attendance'];
        $facts = $row('Days attended', (string) $a['present']).$row('Late arrivals (not deducted)', (string) $a['late'])
            .$row('Paid leave days', (string) $a['paid_leave']).$row('Company holidays', (string) $a['holidays'])
            .$row('Working time', $hours((int) $a['worked_minutes'])).$row('Approved extra hours (not paid)', $hours((int) $a['overtime_minutes']));
        $notes = $d['incomplete_days'] ? '<p>Days without a check-out, not deducted: '.implode(', ', array_map($date, $d['incomplete_days'])).'.</p>' : '';
        $person = $d['employee'];
        $paidBy = $person['payment_method'] ? '<p>Payment method: '.e($person['payment_method']).($person['account'] ? ', account '.e($person['account']) : '').'.</p>' : '';

        $void = $invoice->voided_at === null ? '' : '<div class="void"><strong>VOID</strong><br>Cancelled on '.$date($invoice->voided_at->toDateString()).'. This invoice no longer stands.</div>';

        return '<style>body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#1d3338}h1{font-size:18px;margin:0}table{width:100%;border-collapse:collapse;margin-top:10px}td{border-bottom:1px solid #ccc;padding:6px 4px}.r{text-align:right;white-space:nowrap}.total td{font-weight:bold;font-size:13px;border-top:2px solid #1d3338}.muted{color:#667}.void{border:3px solid #b00020;color:#b00020;text-align:center;padding:8px;margin-bottom:12px}.void strong{font-size:30px}</style>'
            .$void
            .'<h1>'.e((string) ($company['legal_name'] ?: $company['trading_name'])).'</h1><div class="muted">'.e((string) $company['address']).'</div>'
            .'<h2>Salary invoice '.e($invoice->number).'</h2>'
            .'<p><strong>'.e($person['name']).'</strong><br>'.e((string) $person['designation']).'</p>'
            .'<p>Month: '.e(CarbonImmutable::parse($invoice->month.'-01')->format('F Y')).'. Period counted: '.$date($d['period']['from']).' to '.$date($d['period']['to']).'. Issued: '.$date($invoice->issued_at->toDateString()).'.</p>'
            .'<table>'.$lines.'</table><h3>Attendance in this period</h3><table>'.$facts.'</table>'.$notes.$paidBy
            .'<p class="muted">Calculated from recorded attendance. Income tax and other deductions required by law are not included.</p>';
    }

    /** @return array{name: string, designation: string|null, payment_method: string|null, account: string|null} */
    private function person(User $employee): array
    {
        $profile = $employee->employeeProfile;
        $account = (string) ($profile?->bank_account ?? '');

        return [
            'name' => $employee->name,
            'designation' => \App\Models\EmployeeLetterDetail::query()->where('user_id', $employee->id)->first()?->details['designation'] ?? null,
            'payment_method' => $profile?->payment_method,
            // Only the last four digits ever appear.
            'account' => $account === '' ? null : '****'.substr($account, -4),
        ];
    }
}
