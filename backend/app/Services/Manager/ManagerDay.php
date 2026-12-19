<?php

namespace App\Services\Manager;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AttendanceHoliday;
use App\Models\EmployeeAssignment;
use App\Models\User;
use App\Services\Payroll\SalaryStatement;
use App\Services\Support\StaffCapability;
use App\Services\TimeAway;
use App\Services\WorkItemScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a manager sees about the people in their agencies, and what the admin sees about each manager
 * (docs/manager-workspace-plan.md, section 5). Every screen takes its numbers from here:
 *
 *   day            the hours the person can work that date: none on a Sunday, holiday or full day of leave
 *   booked         project hours scheduled for the date
 *   given          the part of the booked time that has a ticket
 *   without_ticket booked minus given
 *   free           day minus booked
 *   over           booked beyond the day, e.g. work left on a day of leave
 *   worked         time logged on the date
 *
 * Read only. A manager is given hours and the tickets of their own agencies, never leave types or reasons. The one
 * thing from a personnel record is the monthly salary of their own team, asked for separately and audited.
 */
class ManagerDay
{
    /** Who a ticket's hours belong to: the helper while it is lent, otherwise the project's employee. */
    private const WORKER = 'COALESCE(t.helper_id, w.employee_id)';

    private const NOTHING = ['tickets' => [], 'projects' => [], 'timer' => null, 'overdue' => 0, 'blocked' => 0, 'in_review' => 0];

    public function __construct(private WorkItemScheduler $scheduler, private TimeAway $away) {}

    /** @return array<string, mixed> */
    public function day(User $manager, CarbonImmutable $date): array
    {
        $people = $this->team($manager->id);
        $own = $this->ownAssignment($manager);
        $detailed = $own === null ? $people : $people->concat([$own]);
        $figures = $this->figures($this->ids($people, $manager), $date, $date);
        $detail = $this->detail($detailed, $date);

        $rows = $people->map(fn (EmployeeAssignment $a): array => [
            ...$this->who($a),
            ...$this->sinceJoining($a, $date->toDateString(), $figures[$a->employee_id][$date->toDateString()]),
            ...$detail[$a->employee_id],
        ])->values();

        return [
            'date' => $date->toDateString(),
            'today' => $this->today()->toDateString(),
            'manager' => $this->person($manager),
            'agencies' => $this->agencies($manager->id),
            'own' => $this->doesOwnWork($manager) ? [
                ...$this->ownWho($manager, $own),
                ...$figures[$manager->id][$date->toDateString()],
                ...($own === null ? self::NOTHING : $detail[$manager->id]),
            ] : null,
            'totals' => $this->totals($rows),
            'people' => $rows->all(),
        ];
    }

    /** Monday to Saturday of the week holding the date. @return array<string, mixed> */
    public function week(User $manager, CarbonImmutable $date): array
    {
        $monday = $date->startOfWeek(CarbonImmutable::MONDAY);
        $saturday = $monday->addDays(5);
        $people = $this->team($manager->id);
        $figures = $this->figures($this->ids($people, $manager), $monday, $saturday);
        $line = function (array $who, int $id, ?EmployeeAssignment $member = null) use ($figures): array {
            $days = collect($figures[$id])->map(fn (array $day, string $date): array => ['date' => $date, ...($member === null ? $day : $this->sinceJoining($member, $date, $day))])->values();

            return [...$who, 'days' => $days->all(), 'totals' => $this->sum($days)];
        };

        $rows = $people->map(fn (EmployeeAssignment $a): array => $line($this->who($a), $a->employee_id, $a))->values();

        return [
            'from' => $monday->toDateString(),
            'to' => $saturday->toDateString(),
            'today' => $this->today()->toDateString(),
            'manager' => $this->person($manager),
            'agencies' => $this->agencies($manager->id),
            'own' => $this->doesOwnWork($manager) ? $line($this->ownWho($manager, $this->ownAssignment($manager)), $manager->id) : null,
            'totals' => $this->sum($rows->pluck('totals')),
            'people' => $rows->all(),
        ];
    }

    /** One line for each manager, and the agencies nobody manages. @return array<string, mixed> */
    public function overview(CarbonImmutable $date, array $filters = []): array
    {
        $assigned = DB::table('agency_profiles')->whereNotNull('account_manager_id')->distinct()->pluck('account_manager_id');
        $managers = User::query()
            ->where(fn ($q) => $q->whereIn('id', $assigned)->orWhere(fn ($staff) => $staff->where('role', Role::Employee->value)
                ->where('is_active', true)->whereJsonContains('staff_capabilities', StaffCapability::AGENCY_MANAGER)))
            ->orderBy('name')->get();

        $agencyIds = $managers->mapWithKeys(fn (User $m): array => [$m->id => $this->agencyIds($m->id)]);
        $people = $this->people($agencyIds->flatten()->all());
        $figures = $this->figures($people->pluck('employee_id')->merge($managers->pluck('id'))->unique()->values()->all(), $date, $date);

        $rows = $managers->map(function (User $manager) use ($agencyIds, $people, $figures, $date, $filters): array {
            $members = $people->whereIn('agency_id', $agencyIds[$manager->id])->where('employee_id', '!=', $manager->id)->values();
            $team = $members->map(fn (EmployeeAssignment $a): array => $this->sinceJoining($a, $date->toDateString(), $figures[$a->employee_id][$date->toDateString()]));
            $attention = $members->zip($team)
                ->filter(fn ($pair): bool => in_array($pair[1]['state'], ['room', 'no_tickets', 'clash'], true))
                ->map(fn ($pair): array => [
                    'employee' => $this->person($pair[0]->employee), 'state' => $pair[1]['state'],
                    'free' => $pair[1]['free'], 'without_ticket' => $pair[1]['without_ticket'], 'over' => $pair[1]['over'],
                ])->values()->all();

            return [
                'manager' => [...$this->person($manager), 'created_at' => $manager->created_at?->toDateString(), 'can_open_screen' => StaffCapability::managesAgencies($manager)],
                'agencies' => $this->agencies($manager->id),
                'own' => $this->doesOwnWork($manager) ? $figures[$manager->id][$date->toDateString()] : null,
                'totals' => $this->totals($team),
                // Employee names are held only for filtering; detail rows load on demand.
                '_employee_names' => $members->pluck('employee.name')->all(),
                'attention' => $attention,
            ];
        })->filter(function (array $row) use ($filters): bool {
            $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
            $agency = mb_strtolower(trim((string) ($filters['agency'] ?? '')));
            $names = implode(' ', $row['_employee_names']);
            $matchesSearch = $search === '' || str_contains(mb_strtolower($row['manager']['name'].' '.$names), $search);
            $matchesAgency = $agency === '' || collect($row['agencies'])->contains(fn ($item) => mb_strtolower($item['name']) === $agency);
            $attention = count($row['attention']);
            $matchesWorkload = !isset($filters['workload']) || ($filters['workload'] === 'attention' ? $attention > 0 : $attention === 0);
            $size = $row['totals']['people'];
            $matchesSize = !isset($filters['team_size']) || ($filters['team_size'] === 'small' ? $size <= 5 : ($filters['team_size'] === 'medium' ? $size <= 15 : $size > 15));
            return $matchesSearch && $matchesAgency && $matchesWorkload && $matchesSize && (!($filters['attention_only'] ?? false) || $attention > 0);
        })->sortBy(function (array $row) use ($filters): array {
            $sort = $filters['sort'] ?? 'attention'; $totals = $row['totals'];
            return match ($sort) {
                'name' => [0, mb_strtolower($row['manager']['name'])],
                'team' => [-$totals['people'], mb_strtolower($row['manager']['name'])],
                'workload' => [-($totals['clashes'] * 10000 + count($row['attention']) * 100 + $totals['free']), mb_strtolower($row['manager']['name'])],
                default => [-count($row['attention']), -$totals['clashes'], -$totals['free'], mb_strtolower($row['manager']['name'])],
            };
        })->values();

        $perPage = (int) ($filters['per_page'] ?? 10);
        $page = min(max(1, (int) ($filters['page'] ?? 1)), max(1, (int) ceil($rows->count() / $perPage)));
        $pageRows = $rows->slice(($page - 1) * $perPage, $perPage)->map(function (array $row): array {
            unset($row['_employee_names']); return $row;
        })->values();

        $unmanaged = Agency::query()->where('status', 'active')
            ->whereNotIn('id', DB::table('agency_profiles')->whereNotNull('account_manager_id')->select('agency_id'))
            ->orderBy('name')->get(['id', 'name']);
        $held = $this->people($unmanaged->pluck('id')->all())->countBy('agency_id');

        return [
            'date' => $date->toDateString(),
            'today' => $this->today()->toDateString(),
            'managers' => $pageRows->all(),
            'pagination' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $rows->count(), 'last_page' => max(1, (int) ceil($rows->count() / $perPage))],
            'unmanaged' => $unmanaged->map(fn (Agency $a): array => ['id' => $a->id, 'name' => $a->name, 'people' => $held[$a->id] ?? 0])->values()->all(),
        ];
    }

    /** The monthly salary of each person in the manager's team, and nothing else from their records. @return list<array<string, mixed>> */
    public function salaries(User $manager, SalaryStatement $statements): array
    {
        return $this->team($manager->id)->map(fn (EmployeeAssignment $a): array => [
            ...$this->who($a),
            'salary' => $statements->salaryOf($a->employee),
        ])->values()->all();
    }

    /**
     * A day before someone joined the team was never the manager's to fill, so it is not counted as short. Anything
     * that was booked on it all the same is left as it is.
     *
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    public function sinceJoining(EmployeeAssignment $member, string $date, array $day): array
    {
        $joined = $member->started_at?->copy()->setTimezone(config('app.timezone'))->toDateString();
        if ($joined === null || $date >= $joined || $day['booked'] > 0) {
            return $day;
        }

        return [...$day, 'day' => 0, 'free' => 0, 'state' => 'off', 'away' => 'not_joined'];
    }

    /** The people a manager looks after. A manager is never in their own team: their work is shown apart. @return Collection<int, EmployeeAssignment> */
    public function team(int $managerId): Collection
    {
        return $this->people($this->agencyIds($managerId))->where('employee_id', '!=', $managerId)->values();
    }

    /** A manager who is an employee has project work of their own; an administrator has none to fill. */
    private function doesOwnWork(User $manager): bool
    {
        return $manager->role === Role::Employee;
    }

    private function ownAssignment(User $manager): ?EmployeeAssignment
    {
        return $this->doesOwnWork($manager)
            ? EmployeeAssignment::query()->where('employee_id', $manager->id)->where('status', 'active')->with(['employee', 'agency'])->first()
            : null;
    }

    /** @return array<string, mixed> */
    private function ownWho(User $manager, ?EmployeeAssignment $assignment): array
    {
        return $assignment === null ? ['employee' => $this->person($manager), 'agency' => null] : $this->who($assignment);
    }

    /** @param Collection<int, EmployeeAssignment> $people @return list<int> */
    private function ids(Collection $people, User $manager): array
    {
        return $people->pluck('employee_id')->push($manager->id)->unique()->values()->all();
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, array<string, mixed>>> by employee, then date
     */
    public function figures(array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [];
        for ($date = $from; $date <= $to; $date = $date->addDay()) {
            $dates[] = $date;
        }
        $first = $from->toDateString();
        $last = $to->toDateString();
        $full = WorkItemScheduler::dailyCapacityUnits();
        $away = $this->away->forMany($employeeIds, $from, $to);
        $holidays = AttendanceHoliday::query()->whereDate('date', '>=', $first)->whereDate('date', '<=', $last)->get()
            ->map(fn (AttendanceHoliday $h): string => $h->date->toDateString())->all();

        $booked = $this->byPersonAndDate($this->counted(
            DB::table('work_item_allocations as a')->join('work_items as w', 'w.id', '=', 'a.work_item_id')->whereIn('a.employee_id', $employeeIds),
        ), 'a.employee_id', 'a.work_date', 'a.hours', $first, $last);
        $given = $this->byPersonAndDate($this->counted(
            DB::table('ticket_allocations as a')->join('tickets as t', 't.id', '=', 'a.ticket_id')->join('work_items as w', 'w.id', '=', 't.work_item_id')
                ->whereIn(DB::raw(self::WORKER), $employeeIds)->where('t.status', '!=', 'cancelled'),
        ), self::WORKER, 'a.work_date', 'a.hours', $first, $last);
        $timed = $this->byPersonAndDate(
            DB::table('time_entries as e')->whereIn('e.user_id', $employeeIds)->whereNull('e.deleted_at')->whereNotNull('e.minutes'),
            'e.user_id', 'e.entry_date', 'e.minutes', $first, $last,
        );
        $support = $this->byPersonAndDate(
            DB::table('ticket_time_entries as e')->whereIn('e.user_id', $employeeIds),
            'e.user_id', 'e.entry_date', 'e.minutes', $first, $last,
        );

        $context = $this->scheduler->dateContext();
        $out = [];
        foreach ($employeeIds as $id) {
            foreach ($dates as $date) {
                $key = $date->toDateString();
                // Looking back or at today after the booking cut-off is still looking at a working day.
                $skip = $this->scheduler->skipReason($date, [...$context, 'before_cutoff' => true]);
                $absent = $away[$id][$key] ?? null;
                $day = $skip !== null ? 0 : max(0, $full - ($absent['units'] ?? 0));
                $hours = (int) round(($booked[$id][$key] ?? 0) * 100);
                $withTicket = min($hours, (int) round(($given[$id][$key] ?? 0) * 100));
                $free = max(0, $day - $hours);
                $over = max(0, $hours - $day);

                $out[$id][$key] = [
                    'day' => $day / 100,
                    'booked' => $hours / 100,
                    'given' => $withTicket / 100,
                    'without_ticket' => ($hours - $withTicket) / 100,
                    'free' => $free / 100,
                    'over' => $over / 100,
                    'worked' => round((($timed[$id][$key] ?? 0) + ($support[$id][$key] ?? 0)) / 60, 2),
                    'state' => match (true) {
                        $over > 0 => 'clash',
                        $day === 0 => 'off',
                        $free > 0 => 'room',
                        $hours > $withTicket => 'no_tickets',
                        default => 'full',
                    },
                    'away' => match (true) {
                        $skip !== null => in_array($key, $holidays, true) ? 'holiday' : 'day_off',
                        default => $absent['why'] ?? null,
                    },
                ];
            }
        }

        return $out;
    }

    /** Cancelled work never counts. A completed project keeps the hours up to today and gives back the ones after it. */
    private function counted(Builder $query): Builder
    {
        $today = $this->today()->toDateString();

        return $query->where('w.status', '!=', 'cancelled')
            ->where(fn (Builder $q) => $q->where('w.status', '!=', 'completed')->orWhereDate('a.work_date', '<=', $today));
    }

    /** @return array<int, array<string, float>> */
    private function byPersonAndDate(Builder $query, string $who, string $when, string $amount, string $from, string $to): array
    {
        $rows = $query->whereDate($when, '>=', $from)->whereDate($when, '<=', $to)
            ->selectRaw("{$who} as person, DATE({$when}) as on_date, SUM({$amount}) as total")
            ->groupByRaw("{$who}, DATE({$when})")->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->person][(string) $row->on_date] = (float) $row->total;
        }

        return $out;
    }

    /**
     * The tickets given for one date and what needs attention, per person, inside the agency that holds them.
     *
     * @param  Collection<int, EmployeeAssignment>  $people
     * @return array<int, array<string, mixed>>
     */
    private function detail(Collection $people, CarbonImmutable $date): array
    {
        $key = $date->toDateString();
        $today = $this->today()->toDateString();
        $ids = $people->pluck('employee_id')->all();
        $agencyOf = $people->pluck('agency_id', 'employee_id');

        $tickets = $this->counted(
            DB::table('ticket_allocations as a')->join('tickets as t', 't.id', '=', 'a.ticket_id')->join('work_items as w', 'w.id', '=', 't.work_item_id')
                ->join('agencies as g', 'g.id', '=', 'w.agency_id')->leftJoin('ticket_details as d', 'd.ticket_id', '=', 't.id')
                ->whereIn(DB::raw(self::WORKER), $ids)->where('t.status', '!=', 'cancelled'),
        )->whereDate('a.work_date', $key)->orderBy('w.id')->orderBy('t.position')
            ->get([DB::raw(self::WORKER.' as employee_id'), 'w.agency_id', 'w.id as project_id', 'w.title as project', 't.id', 't.number', 't.title', 't.status', 't.helper_id', 'g.name as agency', 'a.hours', 'g.ticket_prefix', 'd.blocked']);
        $projects = $this->counted(
            DB::table('work_item_allocations as a')->join('work_items as w', 'w.id', '=', 'a.work_item_id')->whereIn('a.employee_id', $ids),
        )->whereDate('a.work_date', $key)->orderBy('w.id')->get(['a.employee_id', 'w.agency_id', 'w.id', 'w.title', 'a.hours']);
        $open = DB::table('tickets as t')->join('work_items as w', 'w.id', '=', 't.work_item_id')->leftJoin('ticket_details as d', 'd.ticket_id', '=', 't.id')
            ->whereIn(DB::raw(self::WORKER), $ids)->whereNotIn('t.status', ['done', 'cancelled'])->whereNotIn('w.status', ['completed', 'cancelled'])
            ->get([DB::raw(self::WORKER.' as employee_id'), 'w.agency_id', 't.helper_id', 't.status', 't.due_date', 'd.blocked']);
        $running = DB::table('time_entries as e')->leftJoin('tickets as t', 't.id', '=', 'e.ticket_id')->leftJoin('work_items as w', 'w.id', '=', 'e.work_item_id')
            ->whereIn('e.user_id', $ids)->where('e.source', 'timer')->whereNull('e.ended_at')->whereNull('e.deleted_at')
            ->get(['e.user_id', 'w.agency_id', 't.title'])->keyBy('user_id');

        $out = [];
        foreach ($ids as $id) {
            // Work of another agency (an earlier assignment) counts in the hours but is not named here.
            // A ticket lent to them is named too, with the agency it is for.
            $here = fn (object $row): bool => (int) $row->employee_id === $id
                && ((int) $row->agency_id === (int) $agencyOf[$id] || (int) ($row->helper_id ?? 0) === $id);
            $mine = $open->filter($here);
            $timer = $running->get($id);

            $out[$id] = [
                'tickets' => $tickets->filter($here)->map(fn (object $t): array => [
                    'id' => $t->id, 'key' => $t->ticket_prefix && $t->number ? "{$t->ticket_prefix}-{$t->number}" : null,
                    'title' => $t->title, 'project' => ['id' => $t->project_id, 'title' => $t->project],
                    'hours' => (float) $t->hours, 'status' => $t->status, 'blocked' => (bool) $t->blocked,
                    'support_for' => $t->helper_id === null ? null : $t->agency,
                ])->values()->all(),
                'projects' => $projects->filter($here)->map(fn (object $p): array => ['id' => $p->id, 'title' => $p->title, 'hours' => (float) $p->hours])->values()->all(),
                'timer' => $timer === null ? null : ['title' => (int) $timer->agency_id === (int) $agencyOf[$id] ? $timer->title : null],
                'overdue' => $mine->filter(fn (object $t): bool => $t->due_date !== null && substr((string) $t->due_date, 0, 10) < $today)->count(),
                'blocked' => $mine->filter(fn (object $t): bool => (bool) $t->blocked)->count(),
                'in_review' => $mine->where('status', 'in_review')->count(),
            ];
        }

        return $out;
    }

    /** @return list<int> */
    private function agencyIds(int $managerId): array
    {
        return DB::table('agency_profiles')->where('account_manager_id', $managerId)->pluck('agency_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return list<array{id: int, name: string, status: string, people: int}> */
    private function agencies(int $managerId): array
    {
        $agencies = Agency::query()->whereIn('id', $this->agencyIds($managerId))->orderBy('name')->get();
        $held = $this->people($agencies->pluck('id')->all())->countBy('agency_id');

        return $agencies->map(fn (Agency $a): array => ['id' => $a->id, 'name' => $a->name, 'status' => $a->status, 'people' => $held[$a->id] ?? 0])->values()->all();
    }

    /**
     * The employees these agencies hold now.
     *
     * @param  list<int>  $agencyIds
     * @return Collection<int, EmployeeAssignment>
     */
    private function people(array $agencyIds): Collection
    {
        return EmployeeAssignment::query()->whereIn('agency_id', $agencyIds)->where('status', 'active')
            ->whereHas('employee', fn ($q) => $q->where('is_active', true))->with(['employee', 'agency'])->get()
            ->sortBy(fn (EmployeeAssignment $a): string => $a->agency->name.' '.$a->employee->name)->values();
    }

    /** @return array<string, mixed> */
    private function who(EmployeeAssignment $assignment): array
    {
        return [
            'employee' => $this->person($assignment->employee),
            'agency' => ['id' => $assignment->agency_id, 'name' => $assignment->agency->name],
        ];
    }

    /** @return array{id: int, name: string, photo_url: string|null} */
    private function person(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'photo_url' => $user->photoUrl()];
    }

    /** Hours added up over rows that each carry the day figures. @return array<string, float> */
    private function sum(Collection $rows): array
    {
        $out = [];
        foreach (['day', 'booked', 'given', 'without_ticket', 'free', 'over', 'worked'] as $key) {
            $out[$key] = round((float) $rows->sum($key), 2);
        }

        return $out;
    }

    /** One date's totals. A person is short when part of their day is unbooked or has no ticket. @return array<string, int|float> */
    private function totals(Collection $rows): array
    {
        return [
            ...$this->sum($rows),
            'people' => $rows->count(),
            'short' => $rows->filter(fn (array $r): bool => in_array($r['state'], ['room', 'no_tickets'], true))->count(),
            'clashes' => $rows->where('state', 'clash')->count(),
            'away' => $rows->where('state', 'off')->count(),
        ];
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
