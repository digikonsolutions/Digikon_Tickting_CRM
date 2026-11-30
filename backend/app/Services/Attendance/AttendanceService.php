<?php

namespace App\Services\Attendance;

use App\Enums\Role;
use App\Models\AttendanceAudit;
use App\Models\AttendanceBreak;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TimeTracker;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The employee's attendance state machine and the numbers around it.
 *
 * Every action is an idempotent transition on one locked employee-day: repeating it (a network retry, a second device, a
 * double click) returns the current state with `repeated: true` and never creates a second record. Times come only from
 * the server clock.
 */
class AttendanceService
{
    public function __construct(private AttendanceNotifier $notifier, private TimeTracker $time) {}

    public function policy(User $user): AttendancePolicy
    {
        return AttendancePolicy::for($user);
    }

    // ---------------------------------------------------------------- reading

    /** @return array<string, mixed> */
    public function today(User $user, bool $repeated = false): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);

        $record = $this->currentRecord($user, $policy);
        $date = $record?->work_date->toDateString() ?? $policy->workDate(now());
        $kind = $this->dayKind($user, $policy, $date);
        $open = $record?->breaks->first(fn (AttendanceBreak $break) => $break->ended_at === null);

        $state = match (true) {
            $record === null || $record->check_in_at === null => 'not_started',
            $record->check_out_at !== null => 'finished',
            $open !== null => 'on_break',
            default => 'working',
        };

        return [
            'server_time' => now()->toIso8601String(),
            'timezone' => $policy->timezone,
            'work_date' => $date,
            'state' => $state,
            'next_actions' => match ($state) {
                'not_started' => $kind['kind'] === 'leave' ? [] : ['check_in'],
                'working' => ['break_start', 'check_out'],
                'on_break' => ['break_end', 'check_out'],
                // Evening work: check in again on the same day, unless the day was closed for a missing check-out.
                'finished' => $record->auto_closed || $kind['kind'] === 'leave' ? [] : ['check_in'],
                default => [],
            },
            'day_kind' => $kind['kind'],
            'day_note' => $kind['note'],
            'record' => $record ? $this->payload($record, $policy) : null,
            'schedule' => $policy->toArray(),
            'tracked_minutes' => $this->trackedMinutes($user, $date),
            'leave' => $kind['kind'] === 'leave' ? $this->leaveOn($user, $date) : null,
            'repeated' => $repeated,
        ];
    }

    /** @return array{id: int, work_requested: bool}|null the approved leave covering a day */
    private function leaveOn(User $user, string $date): ?array
    {
        $leave = LeaveRequest::query()->where('user_id', $user->id)->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();

        return $leave ? ['id' => $leave->id, 'work_requested' => $leave->work_date_requested !== null] : null;
    }

    /**
     * Every day in a range with its status, record and what explains it (holiday, leave, weekly off).
     *
     * @return list<array<string, mixed>>
     */
    public function days(User $user, string $from, string $to): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $today = $policy->today();
        [$joined, $left] = $this->employedBetween($user, $policy);

        $records = AttendanceRecord::query()->with('breaks')->where('user_id', $user->id)->whereBetween('work_date', [$from, $to])->get()->keyBy(fn ($row) => $row->work_date->toDateString());
        $holidays = AttendanceHoliday::query()->whereBetween('date', [$from, $to])->get()->keyBy(fn ($row) => $row->date->toDateString());
        $leave = $this->leaveByDate($user, $from, $to);
        $tracked = TimeEntry::query()->where('user_id', $user->id)->whereBetween('entry_date', [$from, $to])->whereNotNull('minutes')
            ->selectRaw('entry_date, SUM(minutes) as minutes')->groupBy('entry_date')->pluck('minutes', 'entry_date')
            ->mapWithKeys(fn ($minutes, $date) => [substr((string) $date, 0, 10) => (int) $minutes]);

        $rows = [];
        for ($cursor = CarbonImmutable::parse($from); $cursor->toDateString() <= $to; $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            $record = $records->get($date);
            $holiday = $holidays->get($date);
            $leaveRow = $leave[$date] ?? null;

            if ($record !== null) {
                $status = $record->status;
            } elseif ($date < $joined || ($left !== null && $date > $left)) {
                $status = null; // not with us on this day: neither absent nor scheduled
            } elseif ($holiday !== null) {
                $status = 'holiday';
            } elseif ($leaveRow !== null) {
                $status = 'on_leave';
            } elseif (! $policy->isWorkday($date)) {
                $status = 'weekly_off';
            } elseif ($date < $today) {
                $status = 'absent';
            } else {
                $status = null; // today before check-in, or a future day
            }

            $rows[] = [
                'date' => $date,
                'weekday' => $cursor->isoWeekday(),
                'status' => $status,
                'is_today' => $date === $today,
                'is_future' => $date > $today,
                'employed' => $date >= $joined && ($left === null || $date <= $left),
                'holiday' => $holiday?->name,
                'leave' => $leaveRow ? ['type' => $leaveRow['type'], 'half_day' => $leaveRow['half_day']] : null,
                'tracked_minutes' => (int) ($tracked[$date] ?? 0),
                'record' => $record ? $this->payload($record, $policy) : null,
            ];
        }

        return $rows;
    }

    /**
     * Totals for a list of days.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array<string, int|float>
     */
    public function summarize(array $days, AttendancePolicy $policy): array
    {
        $count = fn (string ...$statuses) => count(array_filter($days, fn ($day) => in_array($day['status'], $statuses, true)));
        $worked = array_sum(array_map(fn ($day) => $day['record']['worked_minutes'] ?? 0, $days));
        // A scheduled day is a working day that was not a holiday or approved leave; work on a day off is extra, not scheduled.
        $onSchedule = fn ($day) => ! ($day['record']['off_day_work'] ?? false);
        $scheduled = count(array_filter($days, fn ($day) => in_array($day['status'], ['present', 'late', 'half_day', 'incomplete', 'absent'], true) && $onSchedule($day)));
        $attendedScheduled = count(array_filter($days, fn ($day) => in_array($day['status'], ['present', 'late', 'half_day', 'incomplete'], true) && $onSchedule($day)));

        $sum = fn (callable $of) => (int) array_sum(array_map(fn ($day) => $day['record'] === null ? 0 : $of($day['record']), $days));
        // What a full run of these days asks for, days still to come included: 36 hours for an ordinary week.
        $target = count(array_filter($days, fn ($day) => $day['employed'] && $policy->isWorkday($day['date']) && $day['holiday'] === null && ($day['leave'] === null || $day['leave']['half_day'])));

        return [
            'target_minutes' => $target * $policy->expected,
            'normal_minutes' => $sum(fn ($r) => $r['normal_minutes']),
            'overtime_approved_minutes' => $sum(fn ($r) => ! $r['off_day_work'] && $r['extra_status'] === 'approved' ? $r['extra_minutes'] : 0),
            'day_off_approved_minutes' => $sum(fn ($r) => $r['off_day_work'] && $r['extra_status'] === 'approved' ? $r['extra_minutes'] : 0),
            'extra_pending_minutes' => $sum(fn ($r) => $r['extra_status'] === 'pending' ? $r['extra_minutes'] : 0),
            'day_off_days' => count(array_filter($days, fn ($day) => ($day['record']['off_day_work'] ?? false) === true)),
            'scheduled_days' => $scheduled,
            'present' => count(array_filter($days, fn ($day) => in_array($day['status'], ['present', 'late', 'half_day', 'incomplete'], true) && $onSchedule($day))),
            'present_scheduled' => $attendedScheduled,
            'on_time' => $count('present'),
            'late' => count(array_filter($days, fn ($day) => ($day['record']['is_late'] ?? false) === true)),
            'half_day' => $count('half_day'),
            'incomplete' => $count('incomplete'),
            'absent' => $count('absent'),
            'on_leave' => $count('on_leave'),
            'holidays' => $count('holiday'),
            'weekly_off' => $count('weekly_off'),
            'worked_minutes' => (int) $worked,
            'break_minutes' => (int) array_sum(array_map(fn ($day) => $day['record']['break_minutes'] ?? 0, $days)),
            'overtime_minutes' => (int) array_sum(array_map(fn ($day) => $day['record']['overtime_minutes'] ?? 0, $days)),
            'tracked_minutes' => (int) array_sum(array_map(fn ($day) => $day['tracked_minutes'], $days)),
            'expected_minutes' => $scheduled * $policy->expected,
        ];
    }

    // ---------------------------------------------------------------- actions

    /** @return array<string, mixed> */
    public function checkIn(User $user): array
    {
        // Two check-ins arriving together wait for each other here, so the second one sees the first.
        return DB::transaction(function () use ($user): array {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            return $this->doCheckIn($user);
        });
    }

    /** @return array<string, mixed> */
    private function doCheckIn(User $user): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $now = now();
        $date = $policy->workDate($now);

        $open = $this->openRecord($user);
        if ($open !== null) {
            $openDate = $open->work_date->toDateString();
            if ($openDate >= $date || $now->getTimestamp() < $policy->shiftEnd($openDate)->getTimestamp()) {
                return $this->today($user, repeated: true); // already checked in (maybe on another device)
            }
            // An earlier day was never checked out of: close it, so it cannot swallow this one.
            $this->autoClose($open, $policy);
        }

        $leave = $this->leaveByDate($user, $date, $date)[$date] ?? null;
        if ($leave !== null && ! $leave['half_day']) {
            $this->fail('check_in', 'You have approved leave today. Ask an administrator to cancel the leave first if you are working.');
        }

        $existing = AttendanceRecord::query()->where('user_id', $user->id)->where('work_date', $date)->first();
        if ($existing !== null && $existing->auto_closed) {
            $this->fail('check_in', 'Today was closed because there was no check-out. Request a correction first.');
        }

        $record = $existing !== null ? $this->reopen($existing, $now) : $this->createRecord($user, $date, $now, $policy);
        $record = $this->recompute($record, $policy);
        $local = $now->setTimezone($policy->timezone)->format('H:i');
        $this->notifier->activity($user, 'check_in', 'Checked in', $existing !== null
            ? "You checked in again at {$local}."
            : "You checked in at {$local}".($record->is_late ? " ({$record->late_minutes} min after your shift start)." : '.'));

        return $this->today($user);
    }

    /** @return array<string, mixed> */
    public function checkOut(User $user, bool $confirmedLong = false): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $now = now();

        $record = DB::transaction(function () use ($user, $now, $policy, $confirmedLong): ?AttendanceRecord {
            $record = $this->lockOpen($user);
            if ($record === null) {
                return null;
            }
            $worked = AttendanceCalculator::metrics($policy, $record->check_in_at, $now, $record->breaks()->get(), $now, $record->work_date->toDateString())['worked_minutes'];
            if (! $confirmedLong && $worked > (int) config('attendance.confirm_after_minutes', 600)) {
                $this->fail('confirm_long_day', "This would record {$this->hm($worked)} of work. Confirm only if you really worked until now; otherwise cancel and request a correction.");
            }
            $this->endOpenBreak($record, $now);
            $record->forceFill(['check_out_at' => $now])->save();
            // The working day is over, so a ticket timer left running ends with it.
            $this->time->stopForUser($user, 'checked_out');

            return $this->recompute($record, $policy);
        });

        if ($record === null) {
            $last = AttendanceRecord::query()->where('user_id', $user->id)->where('work_date', $policy->workDate($now))->first();
            if ($last?->check_out_at !== null) {
                return $this->today($user, repeated: true);
            }
            $this->fail('check_out', 'You have not checked in today. If you forgot to, request a correction.');
        }

        $this->notifier->activity($user, 'check_out', 'Checked out', 'You checked out at '.$now->setTimezone($policy->timezone)->format('H:i').'. Working time today: '.$this->hm($record->worked_minutes).'.');
        if ($record->extra_status === 'pending') {
            $this->notifier->admins('extra_hours', 'Extra hours to approve', "{$user->name} has {$this->hm($record->extraMinutes())} of ".($record->off_day_work ? 'work on a day off' : 'overtime').' on '.$record->work_date->format('D, M j').'.', '/admin/attendance/requests?tab=extra');
        }

        return $this->today($user);
    }

    /** Signing out is not checking out (someone may carry on from another device), so say clearly that the day is still open. */
    public function signedOut(User $user): void
    {
        if ($user->role !== Role::Employee || ($open = $this->openRecord($user)) === null) {
            return;
        }
        $this->notifier->employee(
            $user, 'signed_out_open', 'You are still checked in',
            'You signed out without checking out. Check out when you finish: a day without a check-out counts no working hours until it is corrected.',
            "signed-out-open:{$open->id}"
        );
    }

    /** @return array<string, mixed> */
    public function startBreak(User $user): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $now = now();

        $started = DB::transaction(function () use ($user, $now, $policy): ?bool {
            $record = $this->lockOpen($user);
            if ($record === null) {
                return null;
            }
            if ($record->breaks()->whereNull('ended_at')->exists()) {
                return false;
            }
            $record->breaks()->create(['started_at' => $now, 'source' => 'self']);
            $this->recompute($record->refresh(), $policy);

            return true;
        });

        if ($started === null) {
            $this->fail('break_start', 'Check in before you start a break.');
        }
        if ($started === false) {
            return $this->today($user, repeated: true);
        }
        $this->notifier->activity($user, 'break_start', 'Break started', 'Your break started at '.$now->setTimezone($policy->timezone)->format('H:i').'.');

        return $this->today($user);
    }

    /** @return array<string, mixed> */
    public function endBreak(User $user): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $now = now();

        $minutes = DB::transaction(function () use ($user, $now, $policy): ?int {
            $record = $this->lockOpen($user);
            if ($record === null) {
                return null;
            }
            $break = $record->breaks()->whereNull('ended_at')->first();
            if ($break === null) {
                return -1;
            }
            $break->forceFill(['ended_at' => $now])->save();
            $this->recompute($record->refresh(), $policy);

            return AttendanceCalculator::minutes($break->started_at, $now);
        });

        if ($minutes === null) {
            $this->fail('break_end', 'Check in before you manage breaks.');
        }
        if ($minutes === -1) {
            return $this->today($user, repeated: true); // no break in progress: nothing to end
        }
        $this->notifier->activity($user, 'break_end', 'Break ended', "Your break ended after {$this->hm($minutes)}.");

        return $this->today($user);
    }

    /** Checking in again after checking out: the day opens again and the time in between is not counted. */
    private function reopen(AttendanceRecord $record, CarbonInterface $now): AttendanceRecord
    {
        return DB::transaction(function () use ($record, $now): AttendanceRecord {
            $locked = AttendanceRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($locked->check_out_at !== null) {
                $locked->breaks()->create(['started_at' => $locked->check_out_at, 'ended_at' => $now, 'source' => 'gap']);
                $locked->forceFill(['check_out_at' => null])->save();
            }

            return $locked;
        });
    }

    /** An administrator accepts or refuses a day's overtime or day-off work. */
    public function decideExtra(AttendanceRecord $record, User $admin, bool $approve, ?string $note): AttendanceRecord
    {
        MonthLock::assertOpen($record->work_date->toDateString(), field: 'status');
        $done = DB::transaction(function () use ($record, $admin, $approve, $note): AttendanceRecord {
            $locked = AttendanceRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($locked->extra_status !== 'pending') {
                $this->fail('status', 'These hours are not waiting for a decision.');
            }
            $locked->forceFill(['extra_status' => $approve ? 'approved' : 'rejected', 'extra_reviewed_by' => $admin->id, 'extra_reviewed_at' => now(), 'extra_note' => $note])->save();
            AttendanceAudit::create([
                'user_id' => $locked->user_id, 'actor_id' => $admin->id, 'work_date' => $locked->work_date->toDateString(), 'action' => $approve ? 'extra_approved' : 'extra_rejected',
                'reason' => mb_substr((string) ($note ?? ($approve ? 'Approved.' : 'Not approved.')), 0, 500), 'before' => null, 'after' => ['extra_minutes' => $locked->extraMinutes()],
            ]);

            return $locked;
        });
        $employee = User::query()->findOrFail($done->user_id);
        $this->notifier->employee(
            $employee, 'extra_decided', $approve ? 'Extra hours approved' : 'Extra hours not approved',
            "Your {$this->hm($done->extraMinutes())} of extra work on {$done->work_date->format('D, M j')} ".($approve ? 'was approved.' : 'was not approved.').($note ? " Note: {$note}" : ''),
        );

        return $done;
    }

    // ------------------------------------------------------- admin and corrections

    /**
     * Set a day's times (a correction or an administrator's edit) and record what it replaced. `$in` is required;
     * `$out` null leaves the day open. Breaks already on the day are kept (clipped to the new span).
     */
    public function applyTimes(User $employee, string $date, CarbonInterface $in, ?CarbonInterface $out, string $action, string $reason, ?User $actor): AttendanceRecord
    {
        if ($out !== null && $out->getTimestamp() <= $in->getTimestamp()) {
            throw ValidationException::withMessages(['check_out' => 'Check-out must be after check-in.']);
        }
        MonthLock::assertOpen($date);
        $policy = $this->policy($employee);

        return DB::transaction(function () use ($employee, $date, $in, $out, $action, $reason, $actor, $policy): AttendanceRecord {
            $record = AttendanceRecord::query()->where('user_id', $employee->id)->where('work_date', $date)->lockForUpdate()->first();
            $before = $record ? $this->snapshot($record) : null;

            if ($record === null) {
                $record = $this->createRecord($employee, $date, $in, $policy);
            }
            $record->forceFill(['check_in_at' => $in, 'check_out_at' => $out, 'auto_closed' => false, 'adjusted' => true, 'note' => null])->save();
            if ($out === null) {
                // Still open: keep any break that has not ended; otherwise it is plain.
            } else {
                $this->endOpenBreak($record, $out);
            }
            $record = $this->recompute($record->refresh(), $policy);

            AttendanceAudit::create([
                'user_id' => $employee->id, 'actor_id' => $actor?->id, 'work_date' => $date, 'action' => $action,
                'reason' => mb_substr($reason, 0, 500), 'before' => $before, 'after' => $this->snapshot($record),
            ]);

            return $record;
        });
    }

    /** Remove a day's record (administrators only), keeping an audit row. */
    public function deleteRecord(User $employee, string $date, string $reason, User $actor): void
    {
        MonthLock::assertOpen($date);
        DB::transaction(function () use ($employee, $date, $reason, $actor): void {
            $record = AttendanceRecord::query()->where('user_id', $employee->id)->where('work_date', $date)->lockForUpdate()->first();
            if ($record === null) {
                return;
            }
            AttendanceAudit::create(['user_id' => $employee->id, 'actor_id' => $actor->id, 'work_date' => $date, 'action' => 'admin_delete', 'reason' => mb_substr($reason, 0, 500), 'before' => $this->snapshot($record), 'after' => null]);
            $record->delete();
        });
    }

    /** Close days that were never checked out of (the scheduled shift ended and the auto-close window passed). */
    public function closeStale(User $user, ?AttendancePolicy $policy = null): int
    {
        $policy ??= $this->policy($user);
        $closed = 0;
        $open = AttendanceRecord::query()->with('breaks')->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->get();
        foreach ($open as $record) {
            $date = $record->work_date->toDateString();
            $shiftEnd = $policy->shiftEnd($date);
            // The window after the shift, but never so long that the day is still open when the next shift begins.
            $nextShift = $policy->shiftStart(CarbonImmutable::parse($date)->addDay()->toDateString())->subHour();
            $deadline = $shiftEnd->addHours($policy->autoCloseHours)->min($shiftEnd->max($nextShift));
            if (now()->getTimestamp() < $deadline->getTimestamp()) {
                continue;
            }
            $closed += $this->autoClose($record, $policy) ? 1 : 0;
        }

        return $closed;
    }

    /**
     * Close a day that has no check-out. It is marked incomplete and counts no working time: nothing shows when the
     * person stopped, so the hours stay unproven until a correction is approved.
     */
    private function autoClose(AttendanceRecord $record, AttendancePolicy $policy): bool
    {
        return DB::transaction(function () use ($record, $policy): bool {
            $locked = AttendanceRecord::query()->whereKey($record->id)->lockForUpdate()->first();
            if ($locked === null || $locked->check_out_at !== null) {
                return false;
            }
            $date = $locked->work_date->toDateString();
            $shiftEnd = $policy->shiftEnd($date);
            $out = $locked->check_in_at->getTimestamp() > $shiftEnd->getTimestamp() ? $locked->check_in_at->addMinute() : $shiftEnd;
            $this->endOpenBreak($locked, $out);
            $locked->forceFill(['check_out_at' => $out, 'auto_closed' => true])->save();
            $this->recompute($locked->refresh(), $policy);
            $this->notifier->employee(
                $locked->user ?? User::findOrFail($locked->user_id), 'missed_check_out', 'You did not check out',
                'Your day on '.CarbonImmutable::parse($date)->format('D, M j').' was closed because there was no check-out. No working hours are counted for it until a correction is approved, so request one with the time you finished.',
                "missed-checkout:{$locked->id}"
            );

            return true;
        });
    }

    /**
     * The day a person's attendance begins: the joining date an administrator recorded, or else their first day of
     * attendance (an earlier record always counts). Null while they have not started: nothing is expected of them yet.
     */
    public function startDate(User $user): ?string
    {
        $joined = $user->employeeProfile?->join_date?->toDateString();
        $first = AttendanceRecord::query()->where('user_id', $user->id)->min('work_date');
        $first = $first === null ? null : substr((string) $first, 0, 10);

        return $joined === null || $first === null ? ($joined ?? $first) : min($joined, $first);
    }

    /**
     * The first and (for a deactivated account) last day a person can be expected at work.
     *
     * @return array{0: string, 1: string|null}
     */
    private function employedBetween(User $user, AttendancePolicy $policy): array
    {
        $joined = $this->startDate($user) ?? '9999-12-31';
        if ($user->is_active) {
            return [$joined, null];
        }
        $last = AttendanceRecord::query()->where('user_id', $user->id)->max('work_date');

        return [$joined, $last !== null ? substr((string) $last, 0, 10) : '0000-00-00'];
    }

    // ---------------------------------------------------------------- internals

    /** The day an employee is "in": a still-open record from any day, else today's. */
    private function currentRecord(User $user, AttendancePolicy $policy): ?AttendanceRecord
    {
        return $this->openRecord($user)
            ?? AttendanceRecord::query()->with('breaks')->where('user_id', $user->id)->where('work_date', $policy->workDate(now()))->first();
    }

    private function openRecord(User $user): ?AttendanceRecord
    {
        return AttendanceRecord::query()->with('breaks')->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->orderByDesc('work_date')->first();
    }

    private function lockOpen(User $user): ?AttendanceRecord
    {
        return AttendanceRecord::query()->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->orderByDesc('work_date')->lockForUpdate()->first();
    }

    private function createRecord(User $user, string $date, CarbonInterface $in, AttendancePolicy $policy): AttendanceRecord
    {
        try {
            return AttendanceRecord::create([
                'user_id' => $user->id, 'work_date' => $date, 'check_in_at' => $in, 'status' => 'present',
                'expected_minutes' => $policy->expected,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two devices raced: the other one won. Use its row; nothing is duplicated.
            return AttendanceRecord::query()->where('user_id', $user->id)->where('work_date', $date)->firstOrFail();
        }
    }

    private function endOpenBreak(AttendanceRecord $record, CarbonInterface $at): void
    {
        $record->breaks()->whereNull('ended_at')->get()->each(function (AttendanceBreak $break) use ($at): void {
            $break->forceFill(['ended_at' => $at->getTimestamp() < $break->started_at->getTimestamp() ? $break->started_at : $at])->save();
        });
    }

    /** Recalculate and store a record's numbers and status from its times and breaks. */
    public function recompute(AttendanceRecord $record, AttendancePolicy $policy): AttendanceRecord
    {
        $record->refresh()->load('breaks');
        $date = $record->work_date->toDateString();
        $metrics = AttendanceCalculator::metrics($policy, $record->check_in_at, $record->check_out_at, $record->breaks, now(), $date);
        $holiday = AttendanceHoliday::query()->whereDate('date', $date)->exists();
        if ($holiday) {
            $metrics = ['is_late' => false, 'late_minutes' => 0] + $metrics;
        }
        if ($record->auto_closed) {
            $metrics = ['worked_minutes' => 0, 'overtime_minutes' => 0] + $metrics;
        }
        $offDay = $holiday || ! $policy->isWorkday($date);
        if ($offDay) {
            // All of it is day-off work; counting it as overtime too would count it twice.
            $metrics = ['is_late' => false, 'late_minutes' => 0, 'overtime_minutes' => 0] + $metrics;
        }
        $closed = $record->check_out_at !== null;
        $extra = $closed ? ($offDay ? $metrics['worked_minutes'] : $metrics['overtime_minutes']) : 0;
        // A decision stands only while the hours it was made for stay the same.
        $decided = in_array($record->extra_status, ['approved', 'rejected'], true) && $record->extraMinutes() === $extra;
        if ($extra === 0 || ! $decided) {
            $record->forceFill(['extra_status' => $extra > 0 ? 'pending' : 'none', 'extra_reviewed_by' => null, 'extra_reviewed_at' => null, 'extra_note' => null]);
        }
        $status = AttendanceCalculator::status($policy, $metrics['worked_minutes'], $metrics['is_late'], $closed, $record->auto_closed);
        $record->forceFill([
            ...$metrics,
            'expected_minutes' => $policy->expected,
            'off_day_work' => $offDay,
            // A short visit on a day off is not a "half day": nothing was expected.
            'status' => $offDay && $status === 'half_day' ? 'present' : $status,
        ])->save();

        return $record->refresh()->load('breaks');
    }

    /** @return array{kind: string, note: string|null} */
    private function dayKind(User $user, AttendancePolicy $policy, string $date): array
    {
        $holiday = AttendanceHoliday::query()->whereDate('date', $date)->first();
        if ($holiday !== null) {
            return ['kind' => 'holiday', 'note' => $holiday->name];
        }
        $leave = $this->leaveByDate($user, $date, $date)[$date] ?? null;
        if ($leave !== null && ! $leave['half_day']) {
            return ['kind' => 'leave', 'note' => (string) (config("attendance.leave_types.{$leave['type']}.label") ?? $leave['type'])];
        }
        if (! $policy->isWorkday($date)) {
            return ['kind' => 'weekly_off', 'note' => null];
        }

        return ['kind' => 'workday', 'note' => $leave ? 'Half-day leave' : null];
    }

    /** @return array<string, array{type: string, half_day: bool}> approved leave by date */
    public function leaveByDate(User $user, string $from, string $to): array
    {
        $map = [];
        LeaveRequest::query()->where('user_id', $user->id)->where('status', 'approved')->where('start_date', '<=', $to)->where('end_date', '>=', $from)->get()
            ->each(function (LeaveRequest $leave) use (&$map, $from, $to): void {
                $start = max($leave->start_date->toDateString(), $from);
                $end = min($leave->end_date->toDateString(), $to);
                for ($cursor = CarbonImmutable::parse($start); $cursor->toDateString() <= $end; $cursor = $cursor->addDay()) {
                    $map[$cursor->toDateString()] = ['type' => $leave->type, 'half_day' => (bool) $leave->half_day];
                }
            });

        return $map;
    }

    private function trackedMinutes(User $user, string $date): int
    {
        return (int) TimeEntry::query()->where('user_id', $user->id)->whereDate('entry_date', $date)->whereNotNull('minutes')->sum('minutes');
    }

    /** @return array<string, mixed> */
    public function payload(AttendanceRecord $record, AttendancePolicy $policy): array
    {
        $record->loadMissing('breaks');
        $live = $record->isOpen()
            ? AttendanceCalculator::metrics($policy, $record->check_in_at, null, $record->breaks, now(), $record->work_date->toDateString())
            : null;
        if ($live !== null && $record->off_day_work) {
            $live = ['is_late' => false, 'late_minutes' => 0] + $live;
        }

        return [
            'id' => $record->id,
            'work_date' => $record->work_date->toDateString(),
            'check_in_at' => $record->check_in_at?->toIso8601String(),
            'check_out_at' => $record->check_out_at?->toIso8601String(),
            'status' => $record->status,
            'is_late' => $live['is_late'] ?? $record->is_late,
            'late_minutes' => $live['late_minutes'] ?? $record->late_minutes,
            'span_minutes' => $live['span_minutes'] ?? $record->span_minutes,
            'break_minutes' => $live['break_minutes'] ?? $record->break_minutes,
            'worked_minutes' => $live['worked_minutes'] ?? $record->worked_minutes,
            'overtime_minutes' => $live['overtime_minutes'] ?? $record->overtime_minutes,
            'expected_minutes' => $record->expected_minutes,
            'auto_closed' => $record->auto_closed,
            'adjusted' => $record->adjusted,
            'off_day_work' => $record->off_day_work,
            'normal_minutes' => $record->off_day_work ? 0 : max(0, ($live['worked_minutes'] ?? $record->worked_minutes) - ($live['overtime_minutes'] ?? $record->overtime_minutes)),
            'extra_minutes' => $record->extraMinutes(),
            'extra_status' => $record->extra_status,
            'extra_note' => $record->extra_note,
            'note' => $record->note,
            'breaks' => $record->breaks->map(fn (AttendanceBreak $break) => [
                'id' => $break->id,
                'away' => $break->source === 'gap',
                'started_at' => $break->started_at->toIso8601String(),
                'ended_at' => $break->ended_at?->toIso8601String(),
                'minutes' => AttendanceCalculator::minutes($break->started_at, $break->ended_at ?? now()),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(AttendanceRecord $record): array
    {
        $record->loadMissing('breaks');

        return [
            'check_in_at' => $record->check_in_at?->toIso8601String(),
            'check_out_at' => $record->check_out_at?->toIso8601String(),
            'status' => $record->status,
            'worked_minutes' => $record->worked_minutes,
            'break_minutes' => $record->break_minutes,
        ];
    }

    private function hm(int $minutes): string
    {
        return intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
