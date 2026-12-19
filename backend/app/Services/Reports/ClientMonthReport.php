<?php

namespace App\Services\Reports;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\User;
use App\Services\AgencyBrandingPresenter;
use App\Services\AgencyInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One client's month, as the agency would send it: what was finished, the hours spent per project, what comes next and
 * the key numbers against the month before, under the agency's own name, logo and colour. Plain SQL, no AI; the facts
 * at the end are what "Summarize with AI" may reword (ReportSummaries). Employee names are never included.
 */
class ClientMonthReport
{
    public const MAX_TICKETS = 60;

    public function __construct(private ReportInsights $insights) {}

    /** The client's month, "2026-11". The current month runs to today. */
    public static function period(string $month, ?CarbonImmutable $today = null): array
    {
        $today ??= AgencyInsights::today();
        $from = CarbonImmutable::createFromFormat('!Y-m', $month, config('app.timezone'))->startOfMonth();
        $end = $from->endOfMonth()->startOfDay();

        return [$from, $end->greaterThan($today) ? $today : $end, $end->greaterThan($today)];
    }

    /** @return list<array{value: string, label: string}> the last 12 months, newest first */
    public static function months(?CarbonImmutable $today = null): array
    {
        $today ??= AgencyInsights::today();

        return array_map(fn (int $i): array => ['value' => $today->startOfMonth()->subMonths($i)->format('Y-m'), 'label' => $today->startOfMonth()->subMonths($i)->format('F Y')], range(0, 11));
    }

    /** @return array<string, mixed> */
    public function build(Agency $agency, User $client, string $month, ?CarbonImmutable $today = null): array
    {
        abort_unless($client->role === Role::AgencyClient && (int) $client->agency_id === (int) $agency->id, 404);
        [$from, $to, $partial] = self::period($month, $today);
        $previousFrom = $from->subMonthNoOverflow()->startOfMonth();
        $scope = ReportScope::forClient((int) $agency->id, (int) $client->id);
        $current = $this->insights->metrics($from, $to, $scope);
        $previous = $this->insights->metrics($previousFrom, $previousFrom->endOfMonth()->startOfDay(), $scope);
        $brand = AgencyBrandingPresenter::present($agency);

        $numbers = [];
        foreach (['tickets_done' => 'Tasks completed', 'projects_completed' => 'Projects delivered', 'hours_logged' => 'Hours worked', 'on_time_rate' => 'Delivered on time'] as $key => $label) {
            $numbers[] = ['key' => $key, 'label' => $label, 'unit' => $key === 'hours_logged' ? 'h' : ($key === 'on_time_rate' ? '%' : 'count'), 'current' => $current[$key], 'previous' => $previous[$key]];
        }
        $range = [$from->toDateString(), $to->toDateString()];
        $finished = $this->finishedTickets((int) $agency->id, (int) $client->id, $range);
        $projectsDone = $this->completedProjects((int) $agency->id, (int) $client->id, $range);
        $hours = $this->hoursByProject((int) $agency->id, (int) $client->id, $range);
        $next = $this->openProjects((int) $agency->id, (int) $client->id);

        return [
            'month' => $from->format('Y-m'),
            'label' => $from->format('F Y'),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'partial' => $partial,
            'previous_label' => $previousFrom->format('F Y'),
            'agency' => [
                'name' => $brand['display_name'], 'tagline' => $brand['tagline'], 'logo_url' => $brand['logo_url'],
                'color' => $brand['primary_color'], 'email' => $brand['support_email'],
            ],
            'client' => ['id' => (int) $client->id, 'name' => $client->name],
            'numbers' => $numbers,
            'finished' => ['total' => $finished['total'], 'items' => $finished['items']],
            'projects_completed' => $projectsDone,
            'hours_by_project' => $hours,
            'next' => $next,
            'facts' => $this->facts($numbers, $next, $from->format('F Y'), $previousFrom->format('F Y'), $partial),
            'generated_at' => now()->toISOString(),
        ];
    }

    /** @return array{total: int, items: list<array<string, mixed>>} tickets moved to done in the range, newest first */
    private function finishedTickets(int $agencyId, int $clientId, array $range): array
    {
        $rows = DB::table('ticket_events as e')
            ->join('tickets as t', 't.id', '=', 'e.ticket_id')
            ->join('work_items as wi', 'wi.id', '=', 't.work_item_id')
            ->join('agencies as a', 'a.id', '=', 'wi.agency_id')
            ->where('wi.agency_id', $agencyId)->where('wi.client_id', $clientId)
            ->where('t.status', 'done')
            ->where('e.type', 'status_changed')->where('e.payload->to', 'done')
            ->whereRaw('DATE(e.created_at) >= ? AND DATE(e.created_at) <= ?', $range)
            ->groupBy('t.id', 't.number', 't.title', 'a.ticket_prefix', 'wi.title')
            ->selectRaw('t.id, t.number, t.title, a.ticket_prefix, wi.title AS project, MAX(e.created_at) AS finished_at')
            ->orderByDesc('finished_at')->get();

        return [
            'total' => $rows->count(),
            'items' => $rows->take(self::MAX_TICKETS)->map(fn (object $r): array => [
                'key' => $r->ticket_prefix && $r->number ? "{$r->ticket_prefix}-{$r->number}" : null,
                'title' => $r->title, 'project' => $r->project,
                'finished_on' => CarbonImmutable::parse($r->finished_at)->toDateString(),
            ])->values()->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function completedProjects(int $agencyId, int $clientId, array $range): array
    {
        $finished = 'DATE(COALESCE(completed_at, updated_at))';

        return DB::table('work_items')->where('agency_id', $agencyId)->where('client_id', $clientId)->where('status', 'completed')
            ->whereRaw("{$finished} >= ? AND {$finished} <= ?", $range)
            ->orderByRaw("{$finished} DESC")->get(['id', 'title', 'due_date', 'completed_at', 'updated_at'])
            ->map(function (object $p): array {
                $done = CarbonImmutable::parse($p->completed_at ?? $p->updated_at)->toDateString();

                return ['id' => (int) $p->id, 'title' => $p->title, 'completed_on' => $done, 'due_date' => $p->due_date ? CarbonImmutable::parse($p->due_date)->toDateString() : null,
                    'on_time' => $p->due_date === null || $done <= CarbonImmutable::parse($p->due_date)->toDateString()];
            })->all();
    }

    /** @return list<array{project: string, hours: float}> */
    private function hoursByProject(int $agencyId, int $clientId, array $range): array
    {
        return DB::table('time_entries as te')->join('work_items as wi', 'wi.id', '=', 'te.work_item_id')
            ->where('wi.agency_id', $agencyId)->where('wi.client_id', $clientId)
            ->whereRaw('DATE(te.entry_date) >= ? AND DATE(te.entry_date) <= ?', $range)
            ->groupBy('wi.id', 'wi.title')->selectRaw('wi.title AS project, SUM(te.minutes) AS minutes')
            ->orderByDesc('minutes')->get()
            ->map(fn (object $r): array => ['project' => $r->project, 'hours' => round((int) $r->minutes / 60, 1)])
            ->filter(fn (array $r): bool => $r['hours'] > 0)->values()->all();
    }

    /** Open projects with their progress (finished tickets of all tickets) and due date, soonest first. @return list<array<string, mixed>> */
    private function openProjects(int $agencyId, int $clientId): array
    {
        $projects = DB::table('work_items')->where('agency_id', $agencyId)->where('client_id', $clientId)
            ->whereIn('status', AgencyInsights::OPEN)->orderByRaw('due_date IS NULL')->orderBy('due_date')->limit(10)
            ->get(['id', 'title', 'status', 'due_date']);
        $counts = DB::table('tickets')->whereIn('work_item_id', $projects->pluck('id'))->where('status', '<>', 'cancelled')
            ->selectRaw("work_item_id, COUNT(*) AS total, SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done")
            ->groupBy('work_item_id')->get()->keyBy('work_item_id');

        return $projects->map(fn (object $p): array => [
            'id' => (int) $p->id, 'title' => $p->title, 'status' => $p->status,
            'due_date' => $p->due_date ? CarbonImmutable::parse($p->due_date)->toDateString() : null,
            'tasks_done' => (int) ($counts[$p->id]->done ?? 0), 'tasks_total' => (int) ($counts[$p->id]->total ?? 0),
        ])->all();
    }

    /**
     * Sentences the AI may reword, counts and dates only: no project, ticket or person names leave the system.
     *
     * @return list<array{key: string, severity: string, text: string, people: list<string>}>
     */
    private function facts(array $numbers, array $next, string $label, string $previousLabel, bool $partial): array
    {
        $byKey = array_column($numbers, null, 'key');
        $so = $partial ? ' so far' : '';
        $facts = [];
        $compare = function (string $key, string $what) use ($byKey, $previousLabel): string {
            $m = $byKey[$key];
            $value = $m['unit'] === 'h' ? self::hours($m['current']) : $m['current'];
            if ($m['previous'] === null || $m['previous'] == 0) {
                return "{$what}: {$value}.";
            }
            $before = $m['unit'] === 'h' ? self::hours($m['previous']) : $m['previous'];

            return "{$what}: {$value}, compared with {$before} in {$previousLabel}.";
        };
        if ($byKey['tickets_done']['current'] > 0) {
            $facts[] = ['key' => 'tasks', 'severity' => 'good', 'text' => $compare('tickets_done', "Tasks completed in {$label}{$so}"), 'people' => []];
        }
        if ($byKey['projects_completed']['current'] > 0) {
            $rate = $byKey['on_time_rate']['current'];
            $facts[] = ['key' => 'projects', 'severity' => 'good', 'text' => "Projects delivered in {$label}{$so}: {$byKey['projects_completed']['current']}".($rate !== null ? ", {$rate}% of them on or before the due date." : '.'), 'people' => []];
        }
        if ($byKey['hours_logged']['current'] > 0) {
            $facts[] = ['key' => 'hours', 'severity' => 'info', 'text' => $compare('hours_logged', "Hours worked on your projects in {$label}{$so}"), 'people' => []];
        }
        if ($next !== []) {
            $dated = array_values(array_filter($next, fn (array $p): bool => $p['due_date'] !== null));
            $text = count($next).' '.(count($next) === 1 ? 'project is' : 'projects are').' in progress';
            if ($dated !== []) {
                $text .= '; the next due date is '.CarbonImmutable::parse($dated[0]['due_date'])->format('j F Y');
            }
            $tasksLeft = array_sum(array_map(fn (array $p): int => $p['tasks_total'] - $p['tasks_done'], $next));
            $facts[] = ['key' => 'next', 'severity' => 'info', 'text' => $text.($tasksLeft > 0 ? ", with {$tasksLeft} ".($tasksLeft === 1 ? 'task' : 'tasks').' still to finish.' : '.'), 'people' => []];
        }

        return $facts;
    }

    private static function hours(int|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.').' h';
    }
}
