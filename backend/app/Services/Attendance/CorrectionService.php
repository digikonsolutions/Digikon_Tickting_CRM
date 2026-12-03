<?php

namespace App\Services\Attendance;

use App\Models\AttendanceAudit;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Employees ask for a missed or wrong day to be fixed; administrators approve or reject it, with a record of what changed. */
class CorrectionService
{
    public function __construct(private AttendanceService $attendance, private AttendanceNotifier $notifier) {}

    /**
     * @param  array{work_date: string, kind: string, check_in?: string|null, check_out?: string|null, check_out_next_day?: bool, reason: string}  $data
     */
    public function request(User $employee, array $data): AttendanceCorrection
    {
        $policy = $this->attendance->policy($employee);
        $date = $data['work_date'];
        $today = $policy->today();

        MonthLock::assertOpen($date);
        if ($date > $today) {
            $this->fail('work_date', 'You can only correct a day that has started.');
        }
        if ($date < CarbonImmutable::parse($today)->subDays($policy->correctionWindow)->toDateString()) {
            $this->fail('work_date', "Corrections can only be requested for the last {$policy->correctionWindow} days. Ask an administrator.");
        }
        if (AttendanceCorrection::query()->where('user_id', $employee->id)->where('work_date', $date)->where('status', 'pending')->exists()) {
            $this->fail('work_date', 'You already have a pending request for this day. Wait for it to be reviewed, or cancel it first.');
        }

        $existing = AttendanceRecord::query()->where('user_id', $employee->id)->where('work_date', $date)->first();
        $in = filled($data['check_in'] ?? null) ? $policy->at($date, $data['check_in']) : $existing?->check_in_at;
        $out = filled($data['check_out'] ?? null)
            ? $policy->at($data['check_out_next_day'] ?? false ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date, $data['check_out'])
            : $existing?->check_out_at;

        match ($data['kind']) {
            'missed_check_in' => $in ?? $this->fail('check_in', 'Enter the time you started.'),
            'missed_check_out' => $out ?? $this->fail('check_out', 'Enter the time you finished.'),
            default => ($in !== null && $out !== null) ? null : $this->fail($in === null ? 'check_in' : 'check_out', 'Enter both your start and finish time.'),
        };
        if ($in === null) {
            $this->fail('check_in', 'Enter the time you started.');
        }
        if ($out !== null && $out->getTimestamp() <= $in->getTimestamp()) {
            $this->fail('check_out', 'The finish time must be after the start time.');
        }
        if ($out !== null && $out->getTimestamp() > now()->getTimestamp()) {
            $this->fail('check_out', 'The finish time cannot be in the future.');
        }

        $correction = AttendanceCorrection::create([
            'user_id' => $employee->id, 'work_date' => $date, 'kind' => $data['kind'],
            'requested_check_in' => $in, 'requested_check_out' => $out, 'reason' => $data['reason'],
            'before' => $existing ? ['check_in_at' => $existing->check_in_at?->toIso8601String(), 'check_out_at' => $existing->check_out_at?->toIso8601String(), 'status' => $existing->status] : null,
        ]);

        $correction->refresh();
        $this->notifier->admins('correction_requested', 'Attendance correction requested', "{$employee->name} asked to correct ".CarbonImmutable::parse($date)->format('D, M j').'.');

        return $correction;
    }

    public function approve(AttendanceCorrection $correction, User $admin, ?string $note, bool $overwrite = false): AttendanceCorrection
    {
        $done = DB::transaction(function () use ($correction, $admin, $note, $overwrite): AttendanceCorrection {
            $locked = AttendanceCorrection::query()->whereKey($correction->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                $this->fail('status', 'This request was already '.$locked->status.'.');
            }
            // An administrator's later edit of the same day is not replaced without saying so.
            $edited = AttendanceAudit::query()->where('user_id', $locked->user_id)->where('work_date', $locked->work_date->toDateString())
                ->whereIn('action', ['admin_edit', 'admin_delete'])->where('created_at', '>=', $locked->created_at)->exists();
            if ($edited && ! $overwrite) {
                $this->fail('overwrite', 'An administrator changed this day after the request was made. Approving replaces that change. Approve anyway?');
            }
            $employee = User::query()->findOrFail($locked->user_id);
            $record = $this->attendance->applyTimes($employee, $locked->work_date->toDateString(), $locked->requested_check_in, $locked->requested_check_out, 'correction_approved', 'Approved correction #'.$locked->id.': '.$locked->reason, $admin);
            $locked->forceFill([
                'status' => 'approved', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note,
                'after' => ['check_in_at' => $record->check_in_at?->toIso8601String(), 'check_out_at' => $record->check_out_at?->toIso8601String(), 'status' => $record->status],
            ])->save();

            return $locked;
        });

        $this->notifier->employee($done->user, 'correction_decided', 'Correction approved', 'Your correction for '.$done->work_date->format('D, M j').' was approved and applied.'.($note ? " Note: {$note}" : ''));

        return $done;
    }

    public function reject(AttendanceCorrection $correction, User $admin, string $note): AttendanceCorrection
    {
        $done = DB::transaction(function () use ($correction, $admin, $note): AttendanceCorrection {
            $locked = AttendanceCorrection::query()->whereKey($correction->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                $this->fail('status', 'This request was already '.$locked->status.'.');
            }
            $locked->forceFill(['status' => 'rejected', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note])->save();

            return $locked;
        });

        $this->notifier->employee($done->user, 'correction_decided', 'Correction not approved', 'Your correction for '.$done->work_date->format('D, M j')." was not approved. Reason: {$note}");

        return $done;
    }

    public function cancel(AttendanceCorrection $correction, User $employee): AttendanceCorrection
    {
        abort_unless($correction->user_id === $employee->id, 404);
        if ($correction->status !== 'pending') {
            $this->fail('status', 'Only a pending request can be cancelled.');
        }
        $correction->forceFill(['status' => 'cancelled'])->save();

        return $correction;
    }

    /** @return array<string, mixed> */
    public function payload(AttendanceCorrection $correction): array
    {
        $correction->loadMissing(['user', 'reviewer']);

        return [
            'id' => $correction->id,
            'employee' => ['id' => $correction->user_id, 'name' => $correction->user?->name],
            'work_date' => $correction->work_date->toDateString(),
            'timezone' => $this->attendance->policy($correction->user)->timezone,
            'kind' => $correction->kind,
            'requested_check_in' => $correction->requested_check_in?->toIso8601String(),
            'requested_check_out' => $correction->requested_check_out?->toIso8601String(),
            'reason' => $correction->reason,
            'status' => $correction->status,
            'reviewed_by' => $correction->reviewer?->name,
            'reviewed_at' => $correction->reviewed_at?->toIso8601String(),
            'review_note' => $correction->review_note,
            'before' => $correction->before,
            'after' => $correction->after,
            'created_at' => $correction->created_at?->toIso8601String(),
        ];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
