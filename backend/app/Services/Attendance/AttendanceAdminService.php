<?php

namespace App\Services\Attendance;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** What administrators see: the day board, one employee, and the reports. */
class AttendanceAdminService
{
    public function __construct(private AttendanceService $attendance) {}

    /** @return Collection<int, User> active employees, with their profile (for the timezone) */
    public function employees(?string $search = null): Collection
    {
        return User::query()->with('employeeProfile')->where('role', Role::Employee->value)->where('is_active', true)
            ->when($search, fn ($query) => $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->orderBy('name')->get();
    }

    /**
     * The board for one local date: every active employee with where they stand, plus the counts.
     *
     * @return array<string, mixed>
     */
    public function overview(string $date): array
    {
        $setting = AttendanceSetting::current();
        $schedules = AttendanceSchedule::query()->get()->keyBy('user_id');
        $employees = $this->employees();
        $records = AttendanceRecord::query()->with('breaks')->where('work_date', $date)->get()->keyBy('user_id');
        $holiday = AttendanceHoliday::query()->whereDate('date', $date)->first();
        $leaves = LeaveRequest::query()->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->get()->keyBy('user_id');

        // Records that are still open from an earlier day count as "in" today too.
        $stillOpen = AttendanceRecord::query()->with('breaks')->whereNotNull('check_in_at')->whereNull('check_out_at')->where('work_date', '<', $date)->get()->keyBy('user_id');

        $rows = $employees->map(function (User $user) use ($setting, $schedules, $records, $holiday, $leaves, $stillOpen, $date): array {
            $policy = AttendancePolicy::for($user, $setting, $schedules->get($user->id));
            $record = $records->get($user->id) ?? $stillOpen->get($user->id);
            $payload = $record ? $this->attendance->payload($record, $policy) : null;
            $open = $record?->breaks->first(fn ($break) => $break->ended_at === null);
            $today = $policy->today();

            $live = match (true) {
                $record === null => null,
                $record->check_out_at !== null => 'finished',
                $open !== null => 'on_break',
                default => 'working',
            };

            if ($record !== null) {
                $status = $record->status;
            } elseif ($holiday !== null) {
                $status = 'holiday';
            } elseif ($leaves->has($user->id)) {
                $status = 'on_leave';
            } elseif (! $policy->isWorkday($date)) {
                $status = 'weekly_off';
            } elseif ($date < $today) {
                $status = 'absent';
            } else {
                $status = null;
            }
            // Before someone's first day there is nothing to be absent from.
            $startDate = $record === null ? $this->attendance->startDate($user) : null;
            $notStarted = $record === null && ($startDate === null ? $date < $today : $date < $startDate);
            if ($notStarted && $status === 'absent') {
                $status = null;
            }
            $overdue = $record === null && $status === null && ! $notStarted && $date === $today && now()->getTimestamp() > $policy->shiftStart($date)->getTimestamp() + $policy->grace * 60;

            return [
                'employee' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'photo_url' => $user->photoUrl()],
                'status' => $status,
                'live' => $live,
                'waiting' => $record === null && $status === null && ! $notStarted,
                'not_started' => $notStarted,
                'overdue' => $overdue,
                'shift' => ['start' => $policy->start, 'end' => $policy->end, 'timezone' => $policy->timezone],
                'leave_type' => $leaves->get($user->id)?->type,
                'record' => $payload,
            ];
        })->values();

        $count = fn (callable $test) => $rows->filter($test)->count();

        return [
            'date' => $date,
            'scheduler' => self::scheduler(),
            'holiday' => $holiday?->name,
            'generated_at' => now()->toIso8601String(),
            'counts' => [
                'employees' => $rows->count(),
                'checked_in' => $count(fn ($row) => in_array($row['live'], ['working', 'on_break'], true)),
                'on_break' => $count(fn ($row) => $row['live'] === 'on_break'),
                'finished' => $count(fn ($row) => $row['live'] === 'finished'),
                'late' => $count(fn ($row) => ($row['record']['is_late'] ?? false) === true),
                'not_in_yet' => $count(fn ($row) => $row['waiting']),
                'overdue' => $count(fn ($row) => $row['overdue']),
                'absent' => $count(fn ($row) => $row['status'] === 'absent'),
                'on_leave' => $count(fn ($row) => $row['status'] === 'on_leave'),
                'incomplete' => $count(fn ($row) => $row['status'] === 'incomplete'),
                'half_day' => $count(fn ($row) => $row['status'] === 'half_day'),
                'day_off' => $count(fn ($row) => in_array($row['status'], ['holiday', 'weekly_off'], true)),
                'worked_minutes' => (int) $rows->sum(fn ($row) => $row['record']['worked_minutes'] ?? 0),
                'pending_corrections' => \App\Models\AttendanceCorrection::query()->where('status', 'pending')->count(),
                'pending_leave' => LeaveRequest::query()->where('status', 'pending')->count(),
                'pending_extra' => AttendanceRecord::query()->where('extra_status', 'pending')->count(),
            ],
            'rows' => $rows->all(),
        ];
    }

    /** Reminders and automatic closing depend on the scheduler, which leaves a mark every minute. */
    public static function scheduler(): array
    {
        $last = \Illuminate\Support\Facades\Cache::get('scheduler:last_run');

        return ['last_run' => $last, 'running' => $last !== null && CarbonImmutable::parse($last)->greaterThan(now()->subMinutes(10))];
    }

    /**
     * One employee's month: every day, the totals, and what was changed by hand.
     *
     * @return array<string, mixed>
     */
    public function employeeMonth(User $employee, string $month): array
    {
        $from = CarbonImmutable::parse("{$month}-01");
        $to = $from->endOfMonth();
        $policy = $this->attendance->policy($employee);
        $days = $this->attendance->days($employee, $from->toDateString(), $to->toDateString());

        return [
            'employee' => ['id' => $employee->id, 'name' => $employee->name, 'email' => $employee->email, 'photo_url' => $employee->photoUrl()],
            'month' => $from->format('Y-m'),
            'schedule' => $policy->toArray(),
            'days' => $days,
            'summary' => $this->attendance->summarize($days, $policy) + ['rejected_punches' => (int) ($this->rejectedPunches($from->toDateString(), $to->toDateString())[$employee->id] ?? 0)],
            // Ticket time that was changed or removed afterwards, with what it said before.
            'time_changes' => \Illuminate\Support\Facades\DB::table('time_entry_changes')->leftJoin('users', 'users.id', '=', 'time_entry_changes.changed_by')
                ->where('time_entry_changes.user_id', $employee->id)->whereBetween('entry_date', [$from->toDateString(), $to->toDateString().' 23:59:59'])
                ->orderByDesc('time_entry_changes.id')->limit(50)->get(['time_entry_changes.*', 'users.name as actor'])
                ->map(fn ($row) => ['id' => $row->id, 'action' => $row->action, 'actor' => $row->actor, 'before' => json_decode($row->before, true), 'after' => $row->after ? json_decode($row->after, true) : null, 'created_at' => substr((string) $row->created_at, 0, 19)])->all(),
            'audits' => \App\Models\AttendanceAudit::query()->with('actor')->where('user_id', $employee->id)->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])->orderByDesc('id')->limit(50)->get()
                ->map(fn ($audit) => ['id' => $audit->id, 'work_date' => $audit->work_date->toDateString(), 'action' => $audit->action, 'reason' => $audit->reason, 'actor' => $audit->actor?->name, 'before' => $audit->before, 'after' => $audit->after, 'created_at' => $audit->created_at?->toIso8601String()])->all(),
        ];
    }

    /** @return Collection<int, int> punches an administrator rejected, counted per employee */
    private function rejectedPunches(string $from, string $to): Collection
    {
        return \App\Models\AttendanceEvent::query()->where('review_status', 'rejected')
            ->whereBetween('created_at', [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay()])
            ->selectRaw('user_id, COUNT(*) AS total')->groupBy('user_id')->pluck('total', 'user_id');
    }

    /**
     * Per-employee totals for a range (and, when asked, every day), for the report screen and the CSV.
     *
     * @return array{rows: list<array<string, mixed>>, daily: list<array<string, mixed>>}
     */
    public function report(string $from, string $to, ?int $userId = null, bool $withDaily = false): array
    {
        $rows = [];
        $daily = [];
        // People who have since left still appear for the days they worked.
        $leavers = User::query()->with('employeeProfile')->where('role', Role::Employee->value)->where('is_active', false)
            ->whereIn('id', AttendanceRecord::query()->whereBetween('work_date', [$from, $to])->select('user_id'))->get();
        $people = $this->employees()->concat($leavers)->sortBy('name')->values();
        $rejected = $this->rejectedPunches($from, $to);
        foreach ($people->when($userId, fn ($employees) => $employees->where('id', $userId)) as $employee) {
            $policy = $this->attendance->policy($employee);
            $days = $this->attendance->days($employee, $from, $to);
            $summary = $this->attendance->summarize($days, $policy);
            $rows[] = ['employee' => ['id' => $employee->id, 'name' => $employee->name, 'email' => $employee->email], ...$summary, 'rejected_punches' => (int) ($rejected[$employee->id] ?? 0)];
            if ($withDaily) {
                foreach ($days as $day) {
                    if ($day['is_future']) {
                        continue;
                    }
                    $daily[] = ['employee' => $employee->name, 'date' => $day['date'], 'status' => $day['status'] ?? '', 'check_in' => $day['record']['check_in_at'] ?? null, 'check_out' => $day['record']['check_out_at'] ?? null, 'timezone' => $policy->timezone, 'worked_minutes' => $day['record']['worked_minutes'] ?? 0, 'break_minutes' => $day['record']['break_minutes'] ?? 0, 'late_minutes' => $day['record']['late_minutes'] ?? 0, 'overtime_minutes' => $day['record']['overtime_minutes'] ?? 0, 'tracked_minutes' => $day['tracked_minutes'], 'adjusted' => ($day['record']['adjusted'] ?? false) ? 'yes' : '', 'note' => $day['holiday'] ?? ($day['leave']['type'] ?? ''), 'day_off' => ($day['record']['off_day_work'] ?? false) ? 'yes' : '', 'extra_minutes' => $day['record']['extra_minutes'] ?? 0, 'extra_status' => ($day['record']['extra_status'] ?? 'none') === 'none' ? '' : $day['record']['extra_status']];
                }
            }
        }

        return ['rows' => $rows, 'daily' => $daily];
    }
}
