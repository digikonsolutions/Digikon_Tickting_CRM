<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AttendanceMonthClose;
use App\Models\AuditLog;
use App\Models\SalaryInvoice;
use App\Models\User;
use App\Services\Attendance\AttendancePolicy;
use App\Services\Attendance\AttendanceService;
use App\Services\Payroll\SalaryInvoices;
use App\Services\Payroll\SalaryStatement;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Salary: an employee sees their own months and invoices; administrators issue and read them. */
class SalaryController extends Controller
{
    public function __construct(private SalaryStatement $statements, private SalaryInvoices $invoices) {}

    /** This month so far, any earlier month still waiting to be closed, and the issued invoices. */
    public function mine(Request $request): JsonResponse
    {
        $employee = $request->user();
        $today = AttendancePolicy::for($employee)->today();
        $invoices = SalaryInvoice::query()->where('user_id', $employee->id)->whereNull('voided_at')->orderByDesc('month')->limit(36)->get();
        $months = [];
        foreach ([CarbonImmutable::parse($today)->format('Y-m'), CarbonImmutable::parse($today)->startOfMonth()->subMonth()->format('Y-m')] as $i => $month) {
            if ($invoices->contains('month', $month)) {
                continue;
            }
            $statement = $this->statements->build($employee, $month, $i === 0 ? $today : null);
            if ($statement !== null) {
                $state = $i === 0 ? 'in_progress' : 'waiting_for_close';
                // Closed without an invoice: either held for review, or not issued yet (a salary added afterwards).
                if (AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->exists()) {
                    $state = $this->invoices->needsReview($statement) ? 'held' : 'not_issued';
                }
                $months[] = $statement + ['state' => $state];
            }
        }

        return response()->json([
            'salary_on_record' => $this->statements->salaryOf($employee) !== null,
            'started' => app(AttendanceService::class)->startDate($employee),
            'months' => $months,
            'invoices' => $invoices->map(fn (SalaryInvoice $i): array => $this->invoices->summary($i))->values(),
        ]);
    }

    /** Only the caller's own invoice that still stands; anything else is a 404. */
    public function download(Request $request, int $invoice): Response
    {
        return $this->file($request, SalaryInvoice::query()->where('user_id', $request->user()->id)->whereNull('voided_at')->findOrFail($invoice));
    }

    /* --------------------------------------------------------------- admin */

    public function month(Request $request, string $month): JsonResponse
    {
        return $this->monthState($request, $month);
    }

    /**
     * Issues invoices that are missing for a closed month (for example after adding someone's salary). `reviewed`
     * names the held employees the administrator has decided to invoice as calculated.
     */
    public function issue(Request $request, string $month): JsonResponse
    {
        $input = $request->validate(['reviewed' => ['sometimes', 'array', 'max:200'], 'reviewed.*' => ['integer']]);
        AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->firstOrFail();
        $result = $this->invoices->issue($month, $request->user(), array_map('intval', array_values($input['reviewed'] ?? [])));

        return $this->monthState($request, $month, $result['issued']);
    }

    public function adminDownload(Request $request, int $invoice): Response
    {
        return $this->file($request, SalaryInvoice::query()->findOrFail($invoice));
    }

    /** Everyone's pay for the month, so each look at a closed month is written to the audit log. */
    private function monthState(Request $request, string $month, ?int $issued = null): JsonResponse
    {
        $rows = SalaryInvoice::query()->with('user:id,name')->where('month', $month)->whereNull('voided_at')->get();
        $closed = AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->first();
        if ($closed !== null) {
            AuditLog::record($request->user(), 'viewed_salary_month', $closed, $request);
        }
        $missing = User::query()->where('role', Role::Employee->value)->whereIn('id', collect($closed?->rows ?? [])->pluck('employee.id')->diff($rows->pluck('user_id')))->orderBy('name')->get();
        $without = [];
        $held = [];
        $notStarted = [];
        foreach ($missing as $employee) {
            if ($this->statements->salaryOf($employee) === null) {
                $without[] = $employee->name;

                continue;
            }
            $statement = $this->statements->build($employee, $month);
            // A salary but no joining date and no check-in ever: nothing can be counted until one of them exists.
            if ($statement === null && app(AttendanceService::class)->startDate($employee) === null) {
                $notStarted[] = $employee->name;

                continue;
            }
            if ($statement !== null && $this->invoices->needsReview($statement)) {
                $absent = collect($statement['deductions'])->firstWhere('key', 'absent')['days'];
                $held[] = ['employee_id' => $employee->id, 'employee' => $employee->name, 'currency' => $statement['currency'], 'net' => $statement['net'], 'absent_days' => $absent];
            }
        }

        return response()->json([
            'issued_now' => $issued,
            'invoices' => $rows->map(fn (SalaryInvoice $i): array => ['id' => $i->id, 'number' => $i->number, 'employee' => $i->user?->name, 'currency' => $i->data['currency'], 'net' => $i->data['net']])->values(),
            'without_salary' => $without,
            'held' => $held,
            'not_started' => $notStarted,
        ]);
    }

    private function file(Request $request, SalaryInvoice $invoice): Response
    {
        AuditLog::record($request->user(), 'downloaded_document', $invoice, $request);
        $name = $invoice->number.($invoice->voided_at === null ? '' : '-VOID').'.pdf';

        return response($this->invoices->pdf($invoice), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\"",
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
