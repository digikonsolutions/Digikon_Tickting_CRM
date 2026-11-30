<?php

namespace App\Services\Attendance;

use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\LeaveAllowance;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Leave requests, balances and decisions. A request counts against the year it starts in. */
class LeaveService
{
    public function __construct(private AttendanceService $attendance, private AttendanceNotifier $notifier) {}

    /** @return array<string, array{label: string}> */
    public function types(): array
    {
        return config('attendance.leave_types');
    }

    /** @return list<array{type: string, label: string, allowance: float|null, used: float, pending: float, remaining: float|null}> */
    public function balances(User $user, ?int $year = null): array
    {
        $year ??= (int) CarbonImmutable::now($this->attendance->policy($user)->timezone)->year;
        $overrides = LeaveAllowance::query()->where('user_id', $user->id)->where('year', $year)->pluck('days', 'type');
        $usage = LeaveRequest::query()->where('user_id', $user->id)->whereIn('status', ['approved', 'pending'])->whereYear('start_date', $year)
            ->selectRaw('type, status, SUM(days) as days')->groupBy('type', 'status')->get();

        $rows = [];
        foreach ($this->types() as $type => $meta) {
            $allowance = $overrides->has($type) ? (float) $overrides[$type] : ($meta['days'] === null ? null : (float) $meta['days']);
            $used = (float) $usage->where('type', $type)->where('status', 'approved')->sum('days');
            $pending = (float) $usage->where('type', $type)->where('status', 'pending')->sum('days');
            $rows[] = [
                'type' => $type, 'label' => $meta['label'], 'allowance' => $allowance, 'used' => $used, 'pending' => $pending,
                'remaining' => $allowance === null ? null : max(0.0, $allowance - $used - $pending),
            ];
        }

        return $rows;
    }

    /** Working days in a range: not a weekly off, not a company holiday. */
    public function countDays(User $user, string $start, string $end, bool $half = false): float
    {
        $policy = $this->attendance->policy($user);
        $holidays = AttendanceHoliday::query()->whereBetween('date', [$start, $end])->pluck('date')->map(fn ($date) => $date->toDateString())->all();
        $days = 0;
        for ($cursor = CarbonImmutable::parse($start); $cursor->toDateString() <= $end; $cursor = $cursor->addDay()) {
            if ($policy->isWorkday($cursor->toDateString()) && ! in_array($cursor->toDateString(), $holidays, true)) {
                $days++;
            }
        }

        return $half && $start === $end ? ($days > 0 ? 0.5 : 0.0) : (float) $days;
    }

    /** @param array{type: string, start_date: string, end_date: string, half_day?: bool, reason: string} $data */
    public function request(User $employee, array $data): LeaveRequest
    {
        $type = $data['type'];
        $start = $data['start_date'];
        $end = $data['end_date'];
        $half = (bool) ($data['half_day'] ?? false);
        $policy = $this->attendance->policy($employee);

        if (! isset($this->types()[$type])) {
            $this->fail('type', 'Choose a leave type.');
        }
        if ($end < $start) {
            $this->fail('end_date', 'The end date cannot be before the start date.');
        }
        if ($start < CarbonImmutable::parse($policy->today())->subDays(30)->toDateString()) {
            $this->fail('start_date', 'Leave cannot start more than 30 days ago. Ask an administrator.');
        }
        if ($half && $start !== $end) {
            $this->fail('half_day', 'A half day is only for a single date.');
        }

        if (CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) > 366) {
            $this->fail('end_date', 'One request can cover at most a year.');
        }

        MonthLock::assertOpen($start, $end, 'start_date');
        $days = $this->countDays($employee, $start, $end, $half);
        if ($days <= 0) {
            $this->fail('start_date', 'These dates fall on your weekly offs or company holidays, so there is nothing to take leave for.');
        }
        if (LeaveRequest::query()->where('user_id', $employee->id)->whereIn('status', ['pending', 'approved'])->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists()) {
            $this->fail('start_date', 'You already have leave requested or approved on some of these dates.');
        }
        $this->assertBalance($employee, $type, $start, $days);

        $leave = LeaveRequest::create(['user_id' => $employee->id, 'type' => $type, 'start_date' => $start, 'end_date' => $end, 'half_day' => $half, 'days' => $days, 'reason' => $data['reason']]);
        $leave->refresh();
        $this->notifier->admins('leave_requested', 'Leave requested', "{$employee->name} asked for {$days} day(s) of ".$this->types()[$type]['label'].' ('.$this->range($leave).').', '/admin/attendance/requests?tab=leave');

        return $leave;
    }

    public function approve(LeaveRequest $leave, User $admin, ?string $note): LeaveRequest
    {
        MonthLock::assertOpen($leave->start_date->toDateString(), $leave->end_date->toDateString(), 'status');
        $done = DB::transaction(function () use ($leave, $admin, $note): LeaveRequest {
            $locked = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                $this->fail('status', 'This request was already '.$locked->status.'.');
            }
            // Pending days of this very request are already counted, so only check the rest of the year.
            $employee = User::query()->findOrFail($locked->user_id);
            $this->assertBalance($employee, $locked->type, $locked->start_date->toDateString(), 0.0, ignore: $locked->id);
            $worked = $locked->half_day ? null : AttendanceRecord::query()->where('user_id', $employee->id)
                ->whereBetween('work_date', [$locked->start_date->toDateString(), $locked->end_date->toDateString()])->orderBy('work_date')->first();
            if ($worked !== null) {
                $this->fail('status', 'Attendance is already recorded on '.$worked->work_date->format('D, M j').'. Correct that day first, or reject this request.');
            }
            $locked->forceFill(['status' => 'approved', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note])->save();

            return $locked;
        });
        $this->notifier->employee($done->user, 'leave_decided', 'Leave approved', 'Your leave ('.$this->range($done).') was approved.'.($note ? " Note: {$note}" : ''), null, '/my-work/attendance/requests');

        return $done;
    }

    public function reject(LeaveRequest $leave, User $admin, string $note): LeaveRequest
    {
        $done = DB::transaction(function () use ($leave, $admin, $note): LeaveRequest {
            $locked = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                $this->fail('status', 'This request was already '.$locked->status.'.');
            }
            $locked->forceFill(['status' => 'rejected', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note])->save();

            return $locked;
        });
        $this->notifier->employee($done->user, 'leave_decided', 'Leave not approved', 'Your leave ('.$this->range($done).") was not approved. Reason: {$note}", null, '/my-work/attendance/requests');

        return $done;
    }

    /** An employee withdraws a pending request; an administrator may also cancel an approved one. */
    public function cancel(LeaveRequest $leave, User $actor): LeaveRequest
    {
        $own = $leave->user_id === $actor->id;
        abort_unless($own || $actor->role->value === 'admin', 404);
        if (! in_array($leave->status, $own ? ['pending'] : ['pending', 'approved'], true)) {
            $this->fail('status', 'This request can no longer be cancelled.');
        }
        MonthLock::assertOpen($leave->start_date->toDateString(), $leave->end_date->toDateString(), 'status');
        $wasApproved = $leave->status === 'approved';
        $leave->forceFill(['status' => 'cancelled'])->save();
        if (! $own && $wasApproved) {
            $this->notifier->employee($leave->user, 'leave_decided', 'Leave cancelled', 'An administrator cancelled your approved leave ('.$this->range($leave).').', null, '/my-work/attendance/requests');
        }

        return $leave;
    }

    /** An employee on approved leave says they are working today. Nothing changes until an administrator agrees. */
    public function askToWork(LeaveRequest $leave, User $employee, string $note): LeaveRequest
    {
        abort_unless($leave->user_id === $employee->id, 404);
        $today = $this->attendance->policy($employee)->today();
        if ($leave->status !== 'approved' || $leave->half_day || $today < $leave->start_date->toDateString() || $today > $leave->end_date->toDateString()) {
            $this->fail('note', 'You can only ask this on a full day of approved leave, for today.');
        }
        if ($leave->work_date_requested !== null) {
            $this->fail('note', 'You already asked. Wait for the answer.');
        }
        MonthLock::assertOpen($today, field: 'note');
        $leave->forceFill(['work_date_requested' => $today, 'work_request_note' => $note])->save();
        $this->notifier->admins('leave_work_requested', 'Working on a leave day', "{$employee->name} asks to work on ".CarbonImmutable::parse($today)->format('D, M j').' although on approved leave.', '/admin/attendance/requests?tab=leave');

        return $leave;
    }

    /** Agreeing takes that one day out of the leave: the rest stays approved, split in two when the day was in the middle. */
    public function decideWork(LeaveRequest $leave, User $admin, bool $approve, ?string $note): LeaveRequest
    {
        $day = $leave->work_date_requested?->toDateString();
        if ($day === null || $leave->status !== 'approved') {
            $this->fail('status', 'There is nothing to decide on this leave.');
        }
        MonthLock::assertOpen($day, field: 'status');
        DB::transaction(function () use ($leave, $day, $approve): void {
            $locked = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();
            $clear = ['work_date_requested' => null, 'work_request_note' => null];
            if (! $approve) {
                $locked->forceFill($clear)->save();

                return;
            }
            $employee = User::query()->findOrFail($locked->user_id);
            [$start, $end] = [$locked->start_date->toDateString(), $locked->end_date->toDateString()];
            $before = CarbonImmutable::parse($day)->subDay()->toDateString();
            $after = CarbonImmutable::parse($day)->addDay()->toDateString();
            $parts = array_values(array_filter(
                [[$start, $before], [$after, $end]],
                fn (array $p): bool => $p[0] <= $p[1] && $this->countDays($employee, $p[0], $p[1]) > 0,
            ));
            if ($parts === []) {
                $locked->forceFill($clear + ['status' => 'cancelled'])->save();

                return;
            }
            $locked->forceFill($clear + ['start_date' => $parts[0][0], 'end_date' => $parts[0][1], 'days' => $this->countDays($employee, ...$parts[0])])->save();
            if (isset($parts[1])) {
                $rest = $locked->replicate();
                $rest->forceFill(['start_date' => $parts[1][0], 'end_date' => $parts[1][1], 'days' => $this->countDays($employee, ...$parts[1])])->save();
            }
        });
        $when = CarbonImmutable::parse($day)->format('D, M j');
        $this->notifier->employee($leave->user, 'leave_decided', $approve ? 'You can check in' : 'Your leave stays as it was',
            $approve ? "{$when} was taken out of your leave. Check in to start." : "You cannot work on {$when}.".($note ? " Note: {$note}" : ''), null, '/my-work/attendance');

        return $leave->fresh();
    }

    /** @return array<string, mixed> */
    public function payload(LeaveRequest $leave): array
    {
        $leave->loadMissing(['user', 'reviewer']);

        return [
            'id' => $leave->id,
            'employee' => ['id' => $leave->user_id, 'name' => $leave->user?->name],
            'type' => $leave->type,
            'type_label' => $this->types()[$leave->type]['label'] ?? $leave->type,
            'start_date' => $leave->start_date->toDateString(),
            'end_date' => $leave->end_date->toDateString(),
            'half_day' => $leave->half_day,
            'days' => $leave->days,
            'reason' => $leave->reason,
            'status' => $leave->status,
            'reviewed_by' => $leave->reviewer?->name,
            'reviewed_at' => $leave->reviewed_at?->toIso8601String(),
            'review_note' => $leave->review_note,
            'work_date_requested' => $leave->work_date_requested?->toDateString(),
            'work_request_note' => $leave->work_request_note,
            'created_at' => $leave->created_at?->toIso8601String(),
        ];
    }

    private function assertBalance(User $employee, string $type, string $start, float $days, ?int $ignore = null): void
    {
        $year = (int) substr($start, 0, 4);
        $allowance = $this->balances($employee, $year);
        $row = collect($allowance)->firstWhere('type', $type);
        if ($row === null || $row['allowance'] === null) {
            return;
        }
        $pendingOwn = $ignore ? (float) LeaveRequest::query()->whereKey($ignore)->where('status', 'pending')->value('days') : 0.0;
        $remaining = $row['allowance'] - $row['used'] - ($row['pending'] - $pendingOwn);
        if ($days > $remaining + 0.0001 || ($ignore && $pendingOwn > $remaining + 0.0001)) {
            $this->fail('type', 'Not enough '.strtolower($row['label'])." left for {$year}: ".max(0, $remaining).' day(s) remaining.');
        }
    }

    private function range(LeaveRequest $leave): string
    {
        $start = $leave->start_date->format('M j');
        $end = $leave->end_date->format('M j');

        return $start === $end ? $start : "{$start} – {$end}";
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
