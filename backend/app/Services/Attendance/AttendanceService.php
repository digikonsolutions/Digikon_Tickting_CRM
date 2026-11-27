<?php

namespace App\Services\Attendance;

use App\Models\AttendanceAudit;
use App\Models\AttendanceBreak;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Models\TimeEntry;
use App\Models\User;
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
    public function __construct(private AttendanceNotifier $notifier) {}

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
        $date = $record?->work_date->toDateString() ?? $policy->today();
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
                default => [],
            },
            'day_kind' => $kind['kind'],
            'day_note' => $kind['note'],
            'record' => $record ? $this->payload($record, $policy) : null,
            'schedule' => $policy->toArray(),
            'tracked_minutes' => $this->trackedMinutes($user, $date),
            'repeated' => $repeated,
        ];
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

        return [
            'scheduled_days' => $scheduled,
            'present' => $count('present', 'late', 'half_day', 'incomplete'),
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
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $now = now();
        $date = $policy->localDate($now);

        $open = $this->openRecord($user);
        if ($open !== null) {
            return $this->today($user, repeated: true); // already checked in (maybe on another device)
        }

        if ($this->leaveByDate($user, $date, $date)[$date] ?? null) {
            $this->fail('check_in', 'You have approved leave today. Ask an administrator to cancel the leave first if you are working.');
        }

        $existing = AttendanceRecord::query()->where('user_id', $user->id)->where('work_date', $date)->first();
        if ($existing !== null) {
            $this->fail('check_in', 'You already worked today and checked out at '.$existing->check_out_at?->setTimezone($policy->timezone)->format('H:i').'. If that was a mistake, request a correction.');
        }

        $record = $this->createRecord($user, $date, $now, $policy);
        $record = $this->recompute($record, $policy);
        $local = $now->setTimezone($policy->timezone)->format('H:i');
        $this->notifier->activity($user, 'check_in', 'Checked in', "You checked in at {$local}".($record->is_late ? " ({$record->late_minutes} min after your shift start)." : '.'));

        return $this->today($user);
    }

    /** @return array<string, mixed> */
    public function checkOut(User $user): array
    {
        $policy = $this->policy($user);
        $this->closeStale($user, $policy);
        $now = now();

        $record = DB::transaction(function () use ($user, $now, $policy): ?AttendanceRecord {
            $record = $this->lockOpen($user);
            if ($record === null) {
                return null;
            }
            $this->endOpenBreak($record, $now);
            $record->forceFill(['check_out_at' => $now])->save();

            return $this->recompute($record, $policy);
        });

        if ($record === null) {
            $last = AttendanceRecord::query()->where('user_id', $user->id)->where('work_date', $policy->today())->first();
            if ($last?->check_out_at !== null) {
                return $this->today($user, repeated: true);
            }
            $this->fail('check_out', 'You have not checked in today. If you forgot to, request a correction.');
        }

        $this->notifier->activity($user, 'check_out', 'Checked out', 'You checked out at '.$now->setTimezone($policy->timezone)->format('H:i').'. Working time today: '.$this->hm($record->worked_minutes).'.');

        return $this->today($user);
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
            $deadline = $policy->shiftEnd($date)->addHours($policy->autoCloseHours);
            if (now()->getTimestamp() < $deadline->getTimestamp()) {
                continue;
            }
            DB::transaction(function () use ($record, $policy, $date, &$closed): void {
                $locked = AttendanceRecord::query()->whereKey($record->id)->lockForUpdate()->first();
                if ($locked === null || $locked->check_out_at !== null) {
                    return;
                }
                $shiftEnd = $policy->shiftEnd($date);
                $out = $locked->check_in_at->getTimestamp() > $shiftEnd->getTimestamp() ? $locked->check_in_at->addMinute() : $shiftEnd;
                $this->endOpenBreak($locked, $out);
                $locked->forceFill(['check_out_at' => $out, 'auto_closed' => true])->save();
                $this->recompute($locked->refresh(), $policy);
                $closed++;
                $this->notifier->employee(
                    $locked->user ?? User::findOrFail($locked->user_id), 'missed_check_out', 'You did not check out',
                    'Your day on '.CarbonImmutable::parse($date)->format('D, M j').' was closed at '.$out->setTimezone($policy->timezone)->format('H:i').' because there was no check-out. Request a correction if that is wrong.',
                    "missed-checkout:{$locked->id}"
                );
            });
        }

        return $closed;
    }

    // ---------------------------------------------------------------- internals

    /** The day an employee is "in": a still-open record from any day, else today's. */
    private function currentRecord(User $user, AttendancePolicy $policy): ?AttendanceRecord
    {
        return $this->openRecord($user)
            ?? AttendanceRecord::query()->with('breaks')->where('user_id', $user->id)->where('work_date', $policy->today())->first();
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
        $metrics = AttendanceCalculator::metrics($policy, $record->check_in_at, $record->check_out_at, $record->breaks, now());
        $date = $record->work_date->toDateString();
        $holiday = AttendanceHoliday::query()->whereDate('date', $date)->exists();
        $record->forceFill([
            ...$metrics,
            'expected_minutes' => $policy->expected,
            'off_day_work' => $holiday || ! $policy->isWorkday($date),
            'status' => AttendanceCalculator::status($policy, $metrics['worked_minutes'], $metrics['is_late'], $record->check_out_at !== null, $record->auto_closed),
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
            ? AttendanceCalculator::metrics($policy, $record->check_in_at, null, $record->breaks, now())
            : null;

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
            'note' => $record->note,
            'breaks' => $record->breaks->map(fn (AttendanceBreak $break) => [
                'id' => $break->id,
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
