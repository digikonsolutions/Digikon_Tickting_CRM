<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\AdminUpdateLetterDetailsRequest;
use App\Models\AuditLog;
use App\Models\EmployeeLetterDetail;
use App\Models\User;
use App\Services\EmployeeProfileService;
use App\Services\Letters\EmployeeLetterData;
use App\Services\Letters\LetterTemplates;
use App\Services\Letters\PdfLetterWriter;
use App\Services\Letters\WordLetterWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Appointment letters and employment contracts. Administrators only; they carry salary and the full CNIC,
 * so every view and download is written to the audit log and nothing may be cached. Documents are made on
 * request from the current details and are not stored.
 */
class AdminEmployeeLetterController extends Controller
{
    private const MIME = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public function __construct(private EmployeeLetterData $data)
    {
        abort_unless((bool) config('letters.enabled'), 404);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $employee = $this->employee($id);
        AuditLog::record($request->user(), 'viewed_sensitive', $employee, $request);

        return $this->present($employee);
    }

    public function update(AdminUpdateLetterDetailsRequest $request, int $id, EmployeeProfileService $profiles): JsonResponse
    {
        $employee = $this->employee($id);
        // The employee code is printed on both documents; it is created with the profile.
        $profiles->profileFor($employee);

        $record = EmployeeLetterDetail::query()->firstOrNew(['user_id' => $employee->id]);
        $record->details = array_merge($record->details ?? [], $request->validated());
        $record->updated_by = $request->user()->id;
        $record->save();
        AuditLog::record($request->user(), 'updated_letter_details', $employee, $request);

        return $this->present($employee->fresh());
    }

    public function file(Request $request, int $id, string $type, string $format, PdfLetterWriter $pdf, WordLetterWriter $word): Response
    {
        $employee = $this->employee($id);
        $missing = $this->data->missing($employee);
        $blockers = $this->data->blockers($employee);
        if ($missing !== [] || $blockers !== []) {
            return response()->json([
                'message' => $blockers[0] ?? 'Fill in the missing details first: '.implode(', ', array_column($missing, 'label')).'.',
                'missing' => $missing,
            ], 422);
        }

        $template = LetterTemplates::get($type, count($this->data->responsibilities($this->data->details($employee))));
        $values = $this->data->values($employee);
        $content = $format === 'pdf' ? $pdf->write($template, $values) : $word->write($template, $values);
        $inline = $format === 'pdf' && $request->boolean('inline');
        AuditLog::record($request->user(), $inline ? 'previewed_letter' : 'downloaded_letter', $employee, $request);

        $name = "{$type}-{$employee->employeeProfile->employee_code}.{$format}";

        return response($content, 200, [
            'Content-Type' => self::MIME[$format],
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename=\"{$name}\"",
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function present(User $employee): JsonResponse
    {
        $employee->loadMissing('employeeProfile.teamLead');
        $details = $this->data->details($employee);
        $missing = $this->data->missing($employee, $details);
        $blockers = $this->data->blockers($employee);
        $payRate = $employee->employeeProfile?->pay_rate;

        return response()->json([
            'details' => $details,
            'missing' => $missing,
            'blockers' => $blockers,
            'warnings' => $this->data->warnings($employee, $details),
            'ready' => $missing === [] && $blockers === [],
            'team_lead_name' => $employee->employeeProfile?->teamLead?->name,
            'pay_rate' => $payRate === null ? null : (float) $payRate,
            'currencies' => array_keys((array) config('letters.currencies')),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function employee(int $id): User
    {
        return User::query()->where('role', Role::Employee->value)->findOrFail($id);
    }
}
