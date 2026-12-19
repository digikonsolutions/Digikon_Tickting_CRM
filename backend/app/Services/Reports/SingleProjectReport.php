<?php

namespace App\Services\Reports;

use App\Models\WorkItem;
use App\Services\AgencyBrandingPresenter;
use App\Services\AgencyInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One project's status report, as the agency would send it: where it stands (progress, hours against the estimate,
 * schedule), the tickets done, in progress and still to do, and hours worked per week, under the agency's own brand.
 * Plain SQL, no AI; the facts at the end are what "Summarize with AI" may reword. Employee names are never included.
 */
class SingleProjectReport
{
    public const MAX_TICKETS = 80;

    /** @return array<string, mixed> */
    public function build(WorkItem $project, ?CarbonImmutable $today = null): array
    {
        $today ??= AgencyInsights::today();
        $project->loadMissing(['agency', 'client', 'services']);
        $brand = AgencyBrandingPresenter::present($project->agency);
        $tickets = DB::table('tickets as t')->join('work_items as wi', 'wi.id', '=', 't.work_item_id')->join('agencies as a', 'a.id', '=', 'wi.agency_id')
            ->where('t.work_item_id', $project->id)->where('t.status', '<>', 'cancelled')
            ->orderBy('t.position')->orderBy('t.id')
            ->get(['t.id', 't.number', 't.title', 't.status', 't.estimated_hours', 't.due_date', 'a.ticket_prefix']);
        $finishedOn = DB::table('ticket_events')->where('work_item_id', $project->id)->where('type', 'status_changed')->where('payload->to', 'done')
            ->selectRaw('ticket_id, MAX(created_at) AS at')->groupBy('ticket_id')->pluck('at', 'ticket_id');
        $logged = round((int) DB::table('time_entries')->where('work_item_id', $project->id)->sum('minutes') / 60, 1);
        $planned = round((float) DB::table('work_item_allocations')->where('work_item_id', $project->id)->sum('hours'), 1);
        $booked = DB::table('work_item_allocations')->where('work_item_id', $project->id)->whereDate('work_date', '>=', $today->toDateString())
            ->selectRaw('SUM(hours) AS h, MAX(work_date) AS last_day')->first();

        $row = fn (object $t): array => [
            'key' => $t->ticket_prefix && $t->number ? "{$t->ticket_prefix}-{$t->number}" : null,
            'title' => $t->title, 'status' => $t->status,
            'estimated_hours' => $t->estimated_hours !== null ? (float) $t->estimated_hours : null,
            'due_date' => $t->due_date ? CarbonImmutable::parse($t->due_date)->toDateString() : null,
            'finished_on' => isset($finishedOn[$t->id]) ? CarbonImmutable::parse($finishedOn[$t->id])->toDateString() : null,
        ];
        $done = $tickets->where('status', 'done')->map($row)->values();
        $doing = $tickets->whereIn('status', ['in_progress', 'in_review', 'changes_requested', 'blocked', 'waiting'])->map($row)->values();
        $todo = $tickets->whereNotIn('status', ['done', 'in_progress', 'in_review', 'changes_requested', 'blocked', 'waiting'])->map($row)->values();
        $total = $tickets->count();
        $estimated = $project->estimated_hours !== null ? (float) $project->estimated_hours : null;
        $due = $project->due_date ? CarbonImmutable::parse($project->due_date)->startOfDay() : null;
        $lastDay = $booked?->last_day ? CarbonImmutable::parse($booked->last_day)->startOfDay() : null;
        $open = in_array($project->status, AgencyInsights::OPEN, true);
        $schedule = match (true) {
            ! $open => $project->status,
            $due !== null && $due->lessThan($today) => 'overdue',
            $due !== null && $lastDay !== null && $lastDay->greaterThan($due) => 'late',
            default => 'on_track',
        };

        $report = [
            'kind' => 'project',
            'agency' => [
                'name' => $brand['display_name'], 'tagline' => $brand['tagline'], 'logo_url' => $brand['logo_url'],
                'color' => $brand['primary_color'], 'email' => $brand['support_email'],
            ],
            'project' => [
                'id' => $project->id, 'title' => $project->title, 'status' => $project->status,
                'client' => $project->client?->name,
                'services' => $project->services->map(fn ($s): string => $s->label())->values()->all(),
                'start_date' => $project->start_date?->toDateString(), 'due_date' => $due?->toDateString(),
                'completed_on' => $project->completed_at?->toDateString(),
                'planned_finish' => $lastDay?->toDateString(),
                'schedule' => $schedule,
            ],
            'numbers' => [
                'tasks_done' => $done->count(), 'tasks_total' => $total,
                'progress' => $total > 0 ? (int) round($done->count() / $total * 100) : null,
                'hours_logged' => $logged, 'hours_planned' => $planned, 'hours_estimated' => $estimated,
                'hours_left' => round(max(0.0, (float) $tickets->whereNotIn('status', ['done'])->sum(fn (object $t): float => (float) $t->estimated_hours)), 1),
            ],
            'tickets' => [
                'done' => $done->sortByDesc('finished_on')->take(self::MAX_TICKETS)->values()->all(),
                'in_progress' => $doing->take(self::MAX_TICKETS)->all(),
                'to_do' => $todo->take(self::MAX_TICKETS)->all(),
            ],
            'hours_by_week' => $this->hoursByWeek($project->id),
            'generated_at' => now()->toISOString(),
            'range' => ['from' => ($project->start_date ?? $project->created_at)->toDateString(), 'to' => $today->toDateString()],
        ];

        return [...$report, 'facts' => $this->facts($report)];
    }

    /** @return list<array{week: string, hours: float}> the last 12 weeks with time logged, oldest first */
    private function hoursByWeek(int $projectId): array
    {
        $rows = DB::table('time_entries')->where('work_item_id', $projectId)->get(['entry_date', 'minutes']);
        $weeks = [];
        foreach ($rows as $row) {
            $monday = CarbonImmutable::parse($row->entry_date)->startOfWeek()->toDateString();
            $weeks[$monday] = ($weeks[$monday] ?? 0) + (int) $row->minutes;
        }
        ksort($weeks);

        return array_slice(array_map(fn (string $week, int $minutes): array => ['week' => $week, 'hours' => round($minutes / 60, 1)], array_keys($weeks), $weeks), -12);
    }

    /** Counts and dates only: no project, ticket or person names leave the system. @return list<array<string, mixed>> */
    private function facts(array $report): array
    {
        $n = $report['numbers'];
        $p = $report['project'];
        $h = fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.').' h';
        $date = fn (string $d): string => CarbonImmutable::parse($d)->format('j F Y');
        $facts = [];
        if ($n['tasks_total'] > 0) {
            $facts[] = ['key' => 'progress', 'severity' => 'info', 'text' => "{$n['tasks_done']} of {$n['tasks_total']} tasks are finished ({$n['progress']}%).", 'people' => []];
        }
        $facts[] = match ($p['schedule']) {
            'completed' => ['key' => 'schedule', 'severity' => 'good', 'text' => 'The project was delivered'.($p['completed_on'] ? ' on '.$date($p['completed_on']) : '').'.', 'people' => []],
            'overdue' => ['key' => 'schedule', 'severity' => 'danger', 'text' => 'The due date, '.$date($p['due_date']).', has passed and work is still open.', 'people' => []],
            'late' => ['key' => 'schedule', 'severity' => 'warning', 'text' => 'The remaining work is booked until '.$date($p['planned_finish']).', after the due date of '.$date($p['due_date']).'.', 'people' => []],
            'on_track' => ['key' => 'schedule', 'severity' => 'good', 'text' => $p['due_date'] ? 'The project is on track for its due date, '.$date($p['due_date']).'.' : 'The project has no due date yet.', 'people' => []],
            default => ['key' => 'schedule', 'severity' => 'info', 'text' => 'The project is '.str_replace('_', ' ', $p['schedule']).'.', 'people' => []],
        };
        if ($n['hours_logged'] > 0) {
            $facts[] = ['key' => 'hours', 'severity' => 'info', 'text' => 'Hours worked so far: '.$h($n['hours_logged']).($n['hours_estimated'] ? ' of an estimated '.$h($n['hours_estimated']).'.' : '.'), 'people' => []];
        }
        if (count($report['tickets']['in_progress']) > 0 || $n['hours_left'] > 0) {
            $active = count($report['tickets']['in_progress']);
            $facts[] = ['key' => 'next', 'severity' => 'info', 'text' => "{$active} ".($active === 1 ? 'task is' : 'tasks are').' in progress'.($n['hours_left'] > 0 ? ', with about '.$h($n['hours_left']).' of work left.' : '.'), 'people' => []];
        }

        return $facts;
    }
}
