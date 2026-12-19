<?php

namespace App\Services\Reports;

use App\Services\AgencyContracts;
use App\Services\AgencyInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a report means, not only what it holds: each key number against the same-length period before it, forecasts
 * (included hours, project finish, next week's free time), and plain sentences ("facts") saying what stands out. All
 * plain SQL and rules; the AI may later reword the facts (ReportSummaries) but never changes them.
 */
class ReportInsights
{
    public const TABS = ['overview', 'employees', 'projects', 'tickets'];

    /** Which facts each tab speaks about, most relevant first. */
    private const TAB_FACTS = [
        'overview' => ['late_projects', 'hours_runout', 'projects_completed', 'tickets_done', 'on_time_rate', 'unscheduled', 'free_next_week', 'hours_logged', 'tickets_created', 'hours_scheduled'],
        'projects' => ['late_projects', 'unscheduled', 'projects_completed', 'on_time_rate'],
        'employees' => ['free_next_week', 'hours_runout', 'hours_logged', 'hours_scheduled'],
        'tickets' => ['tickets_done', 'tickets_created', 'backlog'],
    ];

    /** @var array<string, array{label: string, unit: string, better: string|null}> */
    private const METRICS = [
        'projects_completed' => ['label' => 'Projects completed', 'unit' => 'count', 'better' => 'up'],
        'on_time_rate' => ['label' => 'Completed on time', 'unit' => '%', 'better' => 'up'],
        'tickets_created' => ['label' => 'Tickets created', 'unit' => 'count', 'better' => null],
        'tickets_done' => ['label' => 'Tickets finished', 'unit' => 'count', 'better' => 'up'],
        'hours_logged' => ['label' => 'Hours logged', 'unit' => 'h', 'better' => null],
        'hours_scheduled' => ['label' => 'Hours scheduled', 'unit' => 'h', 'better' => null],
    ];

    public function __construct(private AgencyContracts $contracts, private AgencyInsights $insights) {}

    /** @return array<string, mixed> */
    public function build(string $tab, ReportFilters $filters, ReportScope $scope, ?CarbonImmutable $today = null): array
    {
        $today ??= AgencyInsights::today();
        $scope = $scope->narrow($filters);
        $days = (int) $filters->from->diffInDays($filters->to) + 1;
        $previousTo = $filters->from->subDay();
        $previousFrom = $previousTo->subDays($days - 1);

        $current = $this->metrics($filters->from, $filters->to, $scope, $filters->employeeId);
        $previous = $this->metrics($previousFrom, $previousTo, $scope, $filters->employeeId);
        $comparison = [];
        foreach (self::METRICS as $key => $meta) {
            $comparison[] = [...$meta, 'key' => $key, 'current' => $current[$key], 'previous' => $previous[$key], 'change_percent' => self::change($current[$key], $previous[$key])];
        }

        $forecasts = [
            'hours' => $scope->kind === ReportScope::OWNER ? $this->hoursForecast((int) $scope->agencyId) : null,
            'projects' => $this->projectForecasts($scope, $filters->employeeId, $today),
            'next_week' => $this->nextWeek($scope, $filters->employeeId, $today),
        ];
        $facts = $this->facts($comparison, $forecasts, $current, $days);
        $wanted = self::TAB_FACTS[$tab] ?? self::TAB_FACTS['overview'];
        $facts = array_values(array_filter($facts, fn (array $f): bool => in_array($f['key'], $wanted, true)));
        usort($facts, fn (array $a, array $b): int => [self::rank($a['severity']), array_search($a['key'], $wanted, true)] <=> [self::rank($b['severity']), array_search($b['key'], $wanted, true)]);

        return [
            'tab' => $tab,
            'range' => $filters->range(),
            'previous_range' => ['from' => $previousFrom->toDateString(), 'to' => $previousTo->toDateString()],
            'comparison' => $comparison,
            'forecasts' => $forecasts,
            'facts' => array_slice($facts, 0, 6),
        ];
    }

    // ---- numbers for one period -------------------------------------------------------------------------------------

    /** @return array<string, int|float|null> */
    public function metrics(CarbonImmutable $from, CarbonImmutable $to, ReportScope $scope, ?int $employeeId = null): array
    {
        [$sql, $bind] = $this->scopeSql($scope, $employeeId);
        $range = [$from->toDateString(), $to->toDateString()];
        $finished = 'DATE(COALESCE(wi.completed_at, wi.updated_at))';
        $completed = DB::table('work_items as wi')->where('wi.status', 'completed')->whereRaw("{$finished} >= ? AND {$finished} <= ?".$sql, [...$range, ...$bind]);
        $completedCount = (int) (clone $completed)->count();
        $onTime = (int) (clone $completed)->whereRaw("(wi.due_date IS NULL OR {$finished} <= DATE(wi.due_date))")->count();

        return [
            'projects_completed' => $completedCount,
            'on_time_rate' => $completedCount > 0 ? (int) round($onTime / $completedCount * 100) : null,
            'tickets_created' => (int) DB::table('tickets as t')->join('work_items as wi', 'wi.id', '=', 't.work_item_id')
                ->whereRaw('DATE(t.created_at) >= ? AND DATE(t.created_at) <= ?'.$sql, [...$range, ...$bind])->count(),
            // A ticket counts once in the period it was last moved to "done" in.
            'tickets_done' => (int) DB::table('ticket_events as e')->join('work_items as wi', 'wi.id', '=', 'e.work_item_id')
                ->where('e.type', 'status_changed')->where('e.payload->to', 'done')
                ->whereRaw('DATE(e.created_at) >= ? AND DATE(e.created_at) <= ?'.$sql, [...$range, ...$bind])->distinct()->count('e.ticket_id'),
            'hours_logged' => round((float) DB::table('time_entries as te')->join('work_items as wi', 'wi.id', '=', 'te.work_item_id')
                ->whereRaw('DATE(te.entry_date) >= ? AND DATE(te.entry_date) <= ?'.$sql, [...$range, ...$bind])->sum('te.minutes') / 60, 1),
            'hours_scheduled' => round((float) DB::table('work_item_allocations as a')->join('work_items as wi', 'wi.id', '=', 'a.work_item_id')
                ->where('wi.status', '<>', 'cancelled')
                ->whereRaw('DATE(a.work_date) >= ? AND DATE(a.work_date) <= ?'.$sql, [...$range, ...$bind])->sum('a.hours'), 1),
        ];
    }

    // ---- forecasts --------------------------------------------------------------------------------------------------

    /** When the included hours run out at the recent pace. Null without an hours limit. @return array<string, mixed>|null */
    private function hoursForecast(int $agencyId): ?array
    {
        $contract = $this->contracts->forAgency($agencyId);
        $allowed = AgencyContracts::limits($contract)['hours'];
        if ($allowed === null || $allowed <= 0) {
            return null;
        }
        $usage = $this->insights->usage($agencyId);
        $remaining = max(0.0, $allowed - (float) $usage['month_hours']);
        $runOut = AgencyContracts::projectedRunOut($remaining, $usage['burn_rate_per_day']);

        return [
            'allowed' => (float) $allowed,
            'used' => round((float) $usage['month_hours'], 1),
            'burn_rate_per_day' => $usage['burn_rate_per_day'],
            'period_end' => $usage['period_end'],
            'projected_run_out' => $runOut,
            'runs_out_early' => $runOut !== null && $usage['period_end'] !== null && $runOut < $usage['period_end'],
        ];
    }

    /**
     * Open projects that look likely to finish late (booked past their due date, or already past it) or that hold
     * ticket work not booked on any day yet. Worst first, at most 8.
     *
     * @return list<array<string, mixed>>
     */
    private function projectForecasts(ReportScope $scope, ?int $employeeId, CarbonImmutable $today): array
    {
        [$sql, $bind] = $this->scopeSql($scope, $employeeId);
        $projects = DB::table('work_items as wi')->leftJoin('users as c', 'c.id', '=', 'wi.client_id')
            ->whereIn('wi.status', AgencyInsights::OPEN)->whereRaw('1 = 1'.$sql, $bind)
            ->get(['wi.id', 'wi.title', 'wi.due_date', 'c.name as client_name']);
        if ($projects->isEmpty()) {
            return [];
        }
        $ids = $projects->pluck('id')->all();
        $remaining = DB::table('tickets')->whereIn('work_item_id', $ids)->whereNotIn('status', ['done', 'cancelled'])
            ->selectRaw('work_item_id, SUM(estimated_hours) AS h')->groupBy('work_item_id')->pluck('h', 'work_item_id');
        $booked = DB::table('work_item_allocations')->whereIn('work_item_id', $ids)->whereDate('work_date', '>=', $today->toDateString())
            ->selectRaw('work_item_id, SUM(hours) AS h, MAX(work_date) AS last_day')->groupBy('work_item_id')->get()->keyBy('work_item_id');

        $rows = $projects->map(function (object $p) use ($remaining, $booked, $today): array {
            $due = $p->due_date ? CarbonImmutable::parse($p->due_date)->startOfDay() : null;
            $future = (float) ($booked[$p->id]->h ?? 0);
            $lastDay = isset($booked[$p->id]) && $booked[$p->id]->last_day ? CarbonImmutable::parse($booked[$p->id]->last_day)->startOfDay() : null;
            $left = round((float) ($remaining[$p->id] ?? 0), 1);
            $unscheduled = round(max(0.0, $left - $future), 1);
            $verdict = match (true) {
                $due !== null && $due->lessThan($today) => 'overdue',
                $due !== null && $lastDay !== null && $lastDay->greaterThan($due) => 'late',
                $unscheduled >= 1 => 'unscheduled',
                default => 'on_track',
            };

            return [
                'id' => (int) $p->id, 'title' => $p->title, 'client_name' => $p->client_name,
                'due_date' => $due?->toDateString(), 'planned_finish' => $lastDay?->toDateString(),
                'hours_left' => $left, 'hours_unscheduled' => $unscheduled,
                'days_late' => $due !== null && $lastDay !== null && $lastDay->greaterThan($due) ? (int) $due->diffInDays($lastDay) : ($due !== null && $due->lessThan($today) ? (int) $due->diffInDays($today) : 0),
                'verdict' => $verdict,
            ];
        })->reject(fn (array $r): bool => $r['verdict'] === 'on_track')
            ->sortBy([fn (array $a, array $b): int => array_search($a['verdict'], ['overdue', 'late', 'unscheduled'], true) <=> array_search($b['verdict'], ['overdue', 'late', 'unscheduled'], true), fn (array $a, array $b): int => $b['days_late'] <=> $a['days_late']])
            ->values();

        return $rows->take(8)->all();
    }

    /**
     * Next week (Monday to the last working day): each held employee's capacity, what is booked on this agency's work,
     * and what is free. @return array{from: string, to: string, capacity: float, booked: float, free: float, people: list<array<string, mixed>>}
     */
    private function nextWeek(ReportScope $scope, ?int $employeeId, CarbonImmutable $today): array
    {
        $from = $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek();
        $to = $from->addDays(max((array) config('scheduling.working_days', [1, 2, 3, 4, 5, 6])) - 1);
        $capacity = Capacity::hours($from, $to);
        [$assignmentSql, $assignmentBind] = $scope->assignmentSql('ea');
        $people = DB::table('employee_assignments as ea')->join('users as u', 'u.id', '=', 'ea.employee_id')
            ->whereRaw("ea.status = 'active'".$assignmentSql, $assignmentBind)
            ->when($employeeId !== null, fn ($q) => $q->where('u.id', $employeeId))
            ->distinct()->orderBy('u.name')->get(['u.id', 'u.name']);
        [$sql, $bind] = $this->scopeSql($scope, null);
        $booked = DB::table('work_item_allocations as a')->join('work_items as wi', 'wi.id', '=', 'a.work_item_id')
            ->where('wi.status', '<>', 'cancelled')->whereIn('a.employee_id', $people->pluck('id'))
            ->whereRaw('DATE(a.work_date) >= ? AND DATE(a.work_date) <= ?'.$sql, [$from->toDateString(), $to->toDateString(), ...$bind])
            ->selectRaw('a.employee_id, SUM(a.hours) AS h')->groupBy('a.employee_id')->pluck('h', 'employee_id');

        $rows = $people->map(fn (object $p): array => [
            'id' => (int) $p->id, 'name' => $p->name, 'capacity' => $capacity,
            'booked' => round((float) ($booked[$p->id] ?? 0), 1),
            'free' => round(max(0.0, $capacity - (float) ($booked[$p->id] ?? 0)), 1),
        ])->values()->all();

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'capacity' => round($capacity * count($rows), 1),
            'booked' => round(array_sum(array_column($rows, 'booked')), 1),
            'free' => round(array_sum(array_column($rows, 'free')), 1),
            'people' => $rows,
        ];
    }

    // ---- facts ------------------------------------------------------------------------------------------------------

    /** @return list<array{key: string, severity: string, text: string, people: list<string>}> */
    private function facts(array $comparison, array $forecasts, array $current, int $days): array
    {
        $facts = [];
        $period = 'the previous '.$days.' '.($days === 1 ? 'day' : 'days');
        foreach ($comparison as $m) {
            if ($m['current'] === null || ($m['current'] == 0 && ($m['previous'] ?? 0) == 0)) {
                continue;
            }
            $value = self::value($m['current'], $m['unit']);
            $text = $m['label'].': '.$value;
            if ($m['previous'] !== null) {
                $text .= match (true) {
                    $m['current'] == $m['previous'] => ', the same as '.$period.'.',
                    default => ', '.($m['current'] > $m['previous'] ? 'up' : 'down').' from '.self::value($m['previous'], $m['unit']).' in '.$period.'.',
                };
            } else {
                $text .= '.';
            }
            $facts[] = self::fact($m['key'], self::trend($m), $text);
        }

        $created = (int) ($current['tickets_created'] ?? 0);
        $done = (int) ($current['tickets_done'] ?? 0);
        if ($created > 0 || $done > 0) {
            $growth = $created - $done;
            $facts[] = self::fact('backlog', $growth > 2 ? 'warning' : 'info', match (true) {
                $growth > 0 => $growth.' more '.($growth === 1 ? 'ticket was' : 'tickets were').' created than finished, so the open list grew.',
                $growth < 0 => -$growth.' more '.(-$growth === 1 ? 'ticket was' : 'tickets were').' finished than created, so the open list shrank.',
                default => 'As many tickets were finished as were created.',
            });
        }

        $hours = $forecasts['hours'];
        if ($hours !== null && $hours['runs_out_early']) {
            $date = CarbonImmutable::parse($hours['projected_run_out']);
            $facts[] = self::fact('hours_runout', 'danger', 'At the recent pace, the included hours ('.self::value($hours['allowed'], 'h').') run out around '.$date->format('D j M').', before the period ends on '.CarbonImmutable::parse($hours['period_end'])->format('D j M').'.');
        }

        $late = array_filter($forecasts['projects'], fn (array $p): bool => in_array($p['verdict'], ['overdue', 'late'], true));
        if ($late !== []) {
            $overdue = count(array_filter($late, fn (array $p): bool => $p['verdict'] === 'overdue'));
            $n = count($late);
            $facts[] = self::fact('late_projects', 'danger', $n.' open '.($n === 1 ? 'project looks' : 'projects look').' likely to finish late'.($overdue > 0 ? ' ('.$overdue.' already past the due date)' : '').'.');
        }
        $unscheduled = array_filter($forecasts['projects'], fn (array $p): bool => $p['hours_unscheduled'] >= 1);
        if ($unscheduled !== []) {
            $hoursOpen = round(array_sum(array_column($unscheduled, 'hours_unscheduled')), 1);
            $n = count($unscheduled);
            $facts[] = self::fact('unscheduled', 'warning', self::value($hoursOpen, 'h').' of ticket work on '.$n.' '.($n === 1 ? 'project is' : 'projects are').' not booked on any day yet.');
        }

        $week = $forecasts['next_week'];
        if ($week['people'] !== []) {
            $full = array_values(array_filter($week['people'], fn (array $p): bool => $p['free'] <= 0));
            $names = array_slice(array_column($full, 'name'), 0, 2);
            $text = 'Next week your team has '.self::value($week['free'], 'h').' free of '.self::value($week['capacity'], 'h').'.';
            if ($names !== []) {
                $text .= ' Fully booked: '.implode(' and ', $names).'.';
            }
            $share = $week['capacity'] > 0 ? $week['free'] / $week['capacity'] : 0;
            $facts[] = self::fact('free_next_week', $share < 0.1 ? 'warning' : 'info', $text, $names);
        }

        return $facts;
    }

    /** Good news, bad news or neither, for a compared number: only a change of 20% or more counts. */
    private static function trend(array $m): string
    {
        if ($m['better'] === null || $m['previous'] === null || $m['change_percent'] === null || abs($m['change_percent']) < 20) {
            return 'info';
        }
        $up = $m['change_percent'] > 0;

        return ($m['better'] === 'up') === $up ? 'good' : 'warning';
    }

    private static function change(int|float|null $current, int|float|null $previous): ?int
    {
        if ($current === null || $previous === null || (float) $previous == 0.0) {
            return null;
        }

        return (int) round(($current - $previous) / $previous * 100);
    }

    private static function value(int|float $value, string $unit): string
    {
        $number = rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');

        return match ($unit) {
            'h' => $number.' h',
            '%' => $number.'%',
            default => $number,
        };
    }

    private static function rank(string $severity): int
    {
        return ['danger' => 0, 'warning' => 1, 'good' => 2, 'info' => 3][$severity] ?? 4;
    }

    /** @return array{key: string, severity: string, text: string, people: list<string>} */
    private static function fact(string $key, string $severity, string $text, array $people = []): array
    {
        return ['key' => $key, 'severity' => $severity, 'text' => $text, 'people' => $people];
    }

    /** @return array{0: string, 1: list<int>} the scope's SQL on `wi`, plus one employee when the filter picks one */
    private function scopeSql(ReportScope $scope, ?int $employeeId): array
    {
        [$sql, $bind] = $scope->projectSql('wi');
        if ($employeeId !== null) {
            $sql .= ' AND wi.employee_id = ?';
            $bind[] = $employeeId;
        }

        return [$sql, $bind];
    }
}
