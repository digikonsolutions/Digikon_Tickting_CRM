<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AgencyContract;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\PlanHoursNotice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * A plan's hours are one shared pool for one month of the plan (never a weekly allowance), counted from the contract's
 * start date. Every employee and project of the agency draws from it.
 *
 * - Days given to projects cannot add up to more than the pool in that plan month.
 * - Time actually logged uses the pool up. When it reaches the total the plan ENDS at once, even with days left:
 *   the contract becomes expired, running timers stop, and nothing new can be booked or logged until an administrator
 *   renews it. Projects and history stay.
 */
class PlanHours
{
    public const ENDED = 'The plan hours for this month are used up, so the plan has ended. It has to be renewed before more work can be booked or logged.';

    /** What agencies, employees and clients read when they try to add work to an ended plan. */
    public const ENDED_EVENT = 'hours_used_up';

    /** The contract that counts for the agency: the live one, else the most recent. */
    public function contract(int $agencyId): ?AgencyContract
    {
        return AgencyContract::query()->where('agency_id', $agencyId)
            ->orderByRaw('CASE WHEN live_agency_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('start_date')->orderByDesc('id')->first();
    }

    /** Whether the agency's plan has ended because its hours ran out. */
    public function ended(int $agencyId): bool
    {
        return $this->contract($agencyId)?->hours_exhausted_at !== null;
    }

    public function assertOpen(int $agencyId, string $field): void
    {
        if ($this->ended($agencyId)) {
            throw ValidationException::withMessages([$field => self::ENDED]);
        }
    }

    /**
     * The plan month holding a date: one month from the contract's start date, repeating while the contract runs.
     * Without a start date the calendar month is used.
     *
     * @return array{start: string, end: string}
     */
    public static function period(?AgencyContract $contract, ?CarbonImmutable $date = null): array
    {
        $timezone = (string) config('app.timezone');
        $date = ($date ?? CarbonImmutable::now($timezone))->startOfDay();
        if ($contract?->start_date === null) {
            return ['start' => $date->startOfMonth()->toDateString(), 'end' => $date->endOfMonth()->toDateString()];
        }
        $anchor = CarbonImmutable::parse($contract->start_date->toDateString(), $timezone);
        $last = $contract->end_date ? CarbonImmutable::parse($contract->end_date->toDateString(), $timezone) : null;
        $limit = $last !== null && $date->greaterThan($last) ? $last : $date;
        $months = 0;
        while ($anchor->addMonthsNoOverflow($months + 1)->lessThanOrEqualTo($limit)) {
            $months++;
        }
        // A contract written as "the 21st to the 21st" is one month: its last day belongs to that month, not a new one.
        if ($months > 0 && $last !== null && $anchor->addMonthsNoOverflow($months)->equalTo($last)) {
            $months--;
        }
        $start = $anchor->addMonthsNoOverflow($months);
        $end = $anchor->addMonthsNoOverflow($months + 1)->subDay();
        if ($last !== null && ($end->greaterThan($last) || $end->addDay()->equalTo($last))) {
            $end = $last;
        }

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()];
    }

    /** Billing choices that keep a shared-team ticket's time out of the plan's hours. */
    private const UNCOUNTED_BILLING = ['non_billable', 'complimentary'];

    /**
     * Whether time on this ticket uses the plan's hours. Project work always does. A support ticket without a project
     * does when its service is done by the shared team (config support.team_services) and it is not free of charge.
     */
    public static function countsTicket(Ticket $ticket): bool
    {
        if ($ticket->work_item_id !== null || ! $ticket->usesLifecycle()) {
            return true;
        }

        return in_array($ticket->service, (array) config('support.team_services'), true)
            && ! in_array($ticket->billing_status, self::UNCOUNTED_BILLING, true);
    }

    /** The same rule for a query joined to tickets as "t", for tickets without a project. */
    private static function teamTickets(Builder $query): void
    {
        $query->whereNull('t.work_item_id')->whereNotNull('t.type')->whereIn('t.service', (array) config('support.team_services'))
            ->where(fn (Builder $q) => $q->whereNull('t.billing_status')->orWhereNotIn('t.billing_status', self::UNCOUNTED_BILLING));
    }

    /** Timer and project time entries that use the agency's plan hours. */
    private function countedEntries(int $agencyId): Builder
    {
        return DB::table('time_entries as te')
            ->leftJoin('work_items as w', 'w.id', '=', 'te.work_item_id')
            ->leftJoin('tickets as t', 't.id', '=', 'te.ticket_id')
            ->whereNull('te.deleted_at')
            ->whereRaw('COALESCE(w.agency_id, t.agency_id) = ?', [$agencyId])
            ->where(fn (Builder $q) => $q->whereNotNull('te.work_item_id')->orWhere(fn (Builder $team) => self::teamTickets($team)));
    }

    /** Minutes logged on the agency's work in a plan month; running timers count up to now when asked. */
    public function usedMinutes(int $agencyId, array $period, bool $withRunning = false, ?int $clientId = null): int
    {
        $query = fn (): Builder => $this->countedEntries($agencyId)
            ->when($clientId !== null, fn ($q) => $q->where('w.client_id', $clientId))
            ->whereDate('te.entry_date', '>=', $period['start'])
            ->whereDate('te.entry_date', '<=', $period['end']);
        $minutes = (int) $query()->whereNotNull('te.minutes')->sum('te.minutes');
        // Time written by hand in the support console on a shared-team ticket. It belongs to no project, so to no one client.
        if ($clientId === null) {
            $minutes += (int) DB::table('ticket_time_entries as s')->join('tickets as t', 't.id', '=', 's.ticket_id')
                ->where('t.agency_id', $agencyId)->where(fn (Builder $q) => self::teamTickets($q))
                ->whereDate('s.entry_date', '>=', $period['start'])->whereDate('s.entry_date', '<=', $period['end'])
                ->sum('s.minutes');
        }
        if ($withRunning) {
            $now = CarbonImmutable::now(config('app.timezone'));
            foreach ($query()->where('te.source', 'timer')->whereNull('te.ended_at')->pluck('te.id') as $id) {
                $started = TimeEntry::query()->find($id)?->started_at;
                $minutes += $started ? (int) ceil($started->diffInSeconds($now, true) / 60) : 0;
            }
        }

        return $minutes;
    }

    /** Hundredths of an hour given to the agency's projects on the days of a plan month. */
    public function bookedUnits(int $agencyId, array $period, ?int $onlyWorkItem = null): int
    {
        return (int) round(100 * (float) DB::table('work_item_allocations as al')
            ->join('work_items as w', 'w.id', '=', 'al.work_item_id')
            ->where('w.agency_id', $agencyId)
            ->where('w.status', '<>', 'cancelled')
            ->when($onlyWorkItem !== null, fn ($q) => $q->where('w.id', $onlyWorkItem))
            ->whereDate('al.work_date', '>=', $period['start'])
            ->whereDate('al.work_date', '<=', $period['end'])
            ->sum('al.hours'));
    }

    /**
     * The pool for the current plan month, or null when the agency's contract sets no hours.
     *
     * @return array{included: float, used: float, booked: float, remaining: float, bookable: float, period_start: string, period_end: string, ended: bool}|null
     */
    public function summary(int $agencyId): ?array
    {
        $contract = $this->contract($agencyId);
        if (! $this->limits($contract)) {
            return null;
        }
        $period = self::period($contract);
        $included = (float) $contract->hours_per_month;
        $used = round($this->usedMinutes($agencyId, $period) / 60, 2);
        $booked = (float) ($this->bookedUnits($agencyId, $period) / 100);
        $ended = $contract->hours_exhausted_at !== null;

        return [
            'included' => $included,
            'used' => $used,
            'booked' => $booked,
            'remaining' => $ended ? 0.0 : max(0.0, round($included - $used, 2)),
            'bookable' => $ended ? 0.0 : max(0.0, round($included - max($booked, $used), 2)),
            'period_start' => $period['start'],
            'period_end' => $period['end'],
            'ended' => $ended,
        ];
    }

    /**
     * One employee's share of the plan month: the hours given to their projects, against the plan's shared pool.
     *
     * @return array{used: float, budget: float, period_start: string, period_end: string}|null
     */
    public function forAssignment(int $agencyId, int $assignmentId): ?array
    {
        return $this->forAssignments($agencyId, [$assignmentId])[$assignmentId] ?? null;
    }

    /**
     * The same for several employees at once, with a fixed number of queries.
     *
     * @param  list<int>  $assignmentIds
     * @return array<int, array{used: float, budget: float, period_start: string, period_end: string}> empty when the plan sets no hours
     */
    public function forAssignments(int $agencyId, array $assignmentIds): array
    {
        $contract = $this->contract($agencyId);
        if (! $this->limits($contract)) {
            return [];
        }
        $period = self::period($contract);
        $booked = DB::table('work_item_allocations as al')
            ->join('work_items as w', 'w.id', '=', 'al.work_item_id')
            ->whereIn('w.assignment_id', $assignmentIds)->where('w.agency_id', $agencyId)->where('w.status', '<>', 'cancelled')
            ->whereDate('al.work_date', '>=', $period['start'])->whereDate('al.work_date', '<=', $period['end'])
            ->selectRaw('w.assignment_id AS id, SUM(al.hours) AS hours')->groupBy('w.assignment_id')
            ->pluck('hours', 'id');

        $result = [];
        foreach ($assignmentIds as $id) {
            $result[$id] = ['used' => round((float) ($booked[$id] ?? 0), 2), 'budget' => (float) $contract->hours_per_month, 'period_start' => $period['start'], 'period_end' => $period['end']];
        }

        return $result;
    }

    /** A new request cannot ask for more than the month still has free. */
    public function assertRequestFits(int $agencyId, float $hours, string $field): void
    {
        $this->assertOpen($agencyId, $field);
        $summary = $this->summary($agencyId);
        if ($summary !== null && $hours > $summary['bookable'] + 0.001) {
            throw ValidationException::withMessages([$field => 'Your plan has '.self::hours($summary['bookable']).' h left to give out this month ('.self::hours($summary['included']).' h in total). Lower the hours.']);
        }
    }

    /**
     * Runs a change to a project's days and refuses it when it pushes a plan month over its pool. Must be called inside
     * a transaction, so a refusal rolls the change back. Lowering or keeping a project's hours is always allowed.
     */
    public function guard(int $agencyId, int $workItemId, string $field, \Closure $change): mixed
    {
        $contract = AgencyContract::query()->whereKey($this->contract($agencyId)?->id)->lockForUpdate()->first();
        if (! $this->limits($contract)) {
            return $change();
        }
        $before = $this->monthsOf($contract, $workItemId);
        $result = $change();
        $included = (int) round((float) $contract->hours_per_month * 100);
        foreach ($this->monthsOf($contract, $workItemId) as $start => [$period, $units]) {
            if ($units <= ($before[$start][1] ?? 0)) {
                continue;
            }
            $this->assertOpen($agencyId, $field);
            $total = $this->bookedUnits($agencyId, $period);
            if ($total > $included) {
                $free = max(0, $included - ($total - $units));
                throw ValidationException::withMessages([$field => 'The plan has '.self::hours($included / 100).' h for the month '.$this->range($period).', and only '.self::hours($free / 100).' h are left for this project. Lower the hours.']);
            }
        }

        return $result;
    }

    /** Refuses time added by hand that is more than the plan month has left. */
    public function assertCanLog(int $agencyId, string $date, int $minutes, string $field, int $alreadyCounted = 0): void
    {
        $this->assertOpen($agencyId, $field);
        $contract = $this->contract($agencyId);
        if (! $this->limits($contract)) {
            return;
        }
        $period = self::period($contract, CarbonImmutable::parse($date, config('app.timezone')));
        $left = (int) round((float) $contract->hours_per_month * 60) - $this->usedMinutes($agencyId, $period) + $alreadyCounted;
        if ($minutes > $left) {
            throw ValidationException::withMessages([$field => 'Only '.self::hours(max(0, $left) / 60).' h are left in the plan for that month.']);
        }
    }

    /** Ends the plan when the current month's pool is used up. Safe to call any number of times. */
    public function check(int $agencyId, bool $withRunning = false): bool
    {
        $contract = $this->contract($agencyId);
        if (! $this->limits($contract) || ! in_array($contract->status, AgencyContract::LIVE, true)) {
            return false;
        }
        $period = self::period($contract);
        if ($this->usedMinutes($agencyId, $period, $withRunning) < (int) round((float) $contract->hours_per_month * 60)) {
            return false;
        }

        $ended = DB::transaction(function () use ($contract): bool {
            $locked = AgencyContract::query()->lockForUpdate()->find($contract->id);
            if ($locked === null || ! in_array($locked->status, AgencyContract::LIVE, true)) {
                return false;
            }
            $locked->forceFill(['status' => 'expired', 'hours_exhausted_at' => now()])->save();
            $locked->record(self::ENDED_EVENT, null, ['hours_per_month' => (float) $locked->hours_per_month]);

            return true;
        });
        if (! $ended) {
            return false;
        }

        $this->stopTimers($agencyId);
        $this->announce($contract->fresh());

        return true;
    }

    private function stopTimers(int $agencyId): void
    {
        // Only timers that draw on the pool stop: other support work is not part of the plan.
        $running = $this->countedEntries($agencyId)->where('te.source', 'timer')->whereNull('te.ended_at')
            ->pluck('te.user_id')->unique();
        foreach (User::query()->whereIn('id', $running)->get() as $user) {
            app(TimeTracker::class)->stop($user, 'plan_hours');
        }
    }

    private function announce(AgencyContract $contract): void
    {
        $hours = self::hours((float) $contract->hours_per_month);
        $owners = User::query()->where('agency_id', $contract->agency_id)->where('role', Role::AgencyOwner->value)->where('is_active', true)->get();
        Notification::send($owners, new PlanHoursNotice([
            'title' => 'Your plan has ended: all hours are used',
            'body' => "All {$hours} h of this month's plan have been used. Ask for a renewal to continue the work.",
            'url_path' => '/agency/dashboard',
        ]));
        $admins = User::query()->where('role', Role::Admin->value)->where('is_active', true)->get();
        $name = DB::table('agencies')->where('id', $contract->agency_id)->value('name');
        Notification::send($admins, new PlanHoursNotice([
            'title' => "Plan ended: {$name} used all hours",
            'body' => "{$name} used all {$hours} h of the month. Renew the contract to let work continue.",
            'url_path' => "/admin/agencies/{$contract->agency_id}",
        ]));
    }

    /** Whether a contract sets an hour pool that still means something (live, paused, or ended by its hours). */
    private function limits(?AgencyContract $contract): bool
    {
        return $contract !== null && $contract->hours_per_month !== null
            && (in_array($contract->status, ['trial', 'active', 'paused'], true) || $contract->hours_exhausted_at !== null);
    }

    /** @return array<string, array{0: array{start: string, end: string}, 1: int}> the project's units per plan month */
    private function monthsOf(AgencyContract $contract, int $workItemId): array
    {
        $months = [];
        foreach (DB::table('work_item_allocations')->where('work_item_id', $workItemId)->get(['work_date', 'hours']) as $row) {
            $period = self::period($contract, CarbonImmutable::parse(substr((string) $row->work_date, 0, 10), config('app.timezone')));
            $units = (int) round((float) $row->hours * 100);
            $months[$period['start']] = [$period, ($months[$period['start']][1] ?? 0) + $units];
        }

        return $months;
    }

    private function range(array $period): string
    {
        return CarbonImmutable::parse($period['start'])->format('j M').' to '.CarbonImmutable::parse($period['end'])->format('j M');
    }

    private static function hours(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
    }
}
