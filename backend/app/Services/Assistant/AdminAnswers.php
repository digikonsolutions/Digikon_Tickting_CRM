<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Support\OnCall;
use App\Services\Reports\AgencySummaryReport;
use App\Services\Reports\AssignmentReport;
use App\Services\Reports\EmployeeUtilizationReport;
use App\Services\Reports\OverviewReport;
use App\Services\Reports\ProjectReport;
use App\Services\Reports\ReportScope;
use Illuminate\Support\Facades\DB;

/** Administrator questions: the whole platform. */
class AdminAnswers extends AnswerSet
{
    public function questions(User $user): array
    {
        return [
            ['key' => 'admin_platform_overview', 'label' => 'How is the platform doing?', 'description' => 'Agencies, open and overdue projects, completion rate and free employees (last 30 days).', 'category' => 'Overview'],
            ['key' => 'admin_overdue_projects', 'label' => 'Which projects are overdue?', 'description' => 'Open projects past their due date, most late first.', 'category' => 'Projects'],
            ['key' => 'admin_unassigned_employees', 'label' => 'Which employees are unassigned?', 'description' => 'Active employees that no agency holds right now.', 'category' => 'People'],
            ['key' => 'admin_over_capacity', 'label' => 'Who is over capacity this week?', 'description' => 'Employees scheduled above 90% of their 36 h week.', 'category' => 'People'],
            ['key' => 'admin_top_agencies', 'label' => 'Which agencies have the most scheduled work this month?', 'description' => 'Top five agencies by scheduled hours.', 'category' => 'Agencies'],
            ['key' => 'admin_on_call', 'label' => 'Who is on call?', 'description' => 'Who is told first about a critical ticket right now, and who is the backup.', 'category' => 'Support'],
            ['key' => 'admin_urgent_unanswered', 'label' => 'Which critical tickets has nobody picked up?', 'description' => 'Critical support tickets with no owner and no answer, oldest first.', 'category' => 'Support'],
            ['key' => 'admin_sla_risk', 'label' => 'Which tickets are close to missing their time?', 'description' => 'Open support tickets whose answer or fix time is nearly up or already missed.', 'category' => 'Support'],
            ['key' => 'admin_unassigned_tickets', 'label' => 'Which support tickets have no owner?', 'description' => 'New support tickets nobody has taken, oldest first.', 'category' => 'Support'],
            ['key' => 'admin_month_end', 'label' => 'What is left to do at month end?', 'description' => 'Last month: pending attendance corrections and leave, whether the month is closed, and salary invoices not yet issued.', 'category' => 'People'],
            ['key' => 'admin_agencies_attention', 'label' => 'Which agencies need attention?', 'description' => 'Contracts ending within 30 days, and agencies with three or more overdue projects.', 'category' => 'Agencies'],
        ];
    }

    private const FINISHED = ['resolved', 'closed', 'rejected', 'cancelled'];

    private function onCall(): array
    {
        $now = app(OnCall::class)->now();

        return [
            'title' => 'Who is on call',
            'blocks' => $now->isEmpty() ? [$this->text('Nobody is on shift. The managers are told about critical tickets.', 'warning')] : [
                $this->listBlock('On call now, first to be told first', $now->map(fn ($u, int $i): array => ['title' => $u->name, 'meta' => $i === 0 ? 'First' : 'Backup', 'href' => '/admin/on-call'])->all()),
            ],
            'empty_message' => null,
        ];
    }

    /** @param  \Illuminate\Support\Collection<int, \App\Models\Ticket>  $tickets */
    private function ticketList(string $title, string $heading, $tickets, string $empty, string $tone): array
    {
        return [
            'title' => $title,
            'blocks' => [$this->listBlock($heading, $tickets->map(fn ($t): array => [
                'title' => "{$t->ref} · {$t->title}", 'subtitle' => $t->agency?->name, 'meta' => $t->created_at?->diffForHumans(), 'tone' => $tone, 'href' => "/staff/tickets/{$t->ref}",
            ])->all())],
            'empty_message' => $tickets->isEmpty() ? $empty : null,
        ];
    }

    private function urgentUnanswered(): array
    {
        $tickets = \App\Models\Ticket::query()->with('agency:id,name')->whereNotNull('type')->where('priority', 'urgent')->where('status', 'new')->whereNull('assigned_to_id')
            ->orderBy('created_at')->limit(10)->get();

        return $this->ticketList('Critical tickets nobody has picked up', 'Oldest first', $tickets, 'Every critical ticket has an owner or an answer.', 'danger');
    }

    private function unassignedTickets(): array
    {
        $tickets = \App\Models\Ticket::query()->with('agency:id,name')->whereNotNull('type')->whereNotNull('ref')->whereNull('assigned_to_id')->whereIn('status', ['new', 'triage'])
            ->orderBy('created_at')->limit(10)->get();

        return $this->ticketList('Support tickets with no owner', 'Oldest first', $tickets, 'Every open support ticket has an owner.', 'warning');
    }

    private function slaRisk(): array
    {
        $ids = DB::table('ticket_sla_clocks')->whereNull('met_at')->whereNull('paused_at')->where(fn ($q) => $q->whereNotNull('at_risk_at')->orWhereNotNull('breached_at'))->pluck('ticket_id');
        $tickets = \App\Models\Ticket::query()->with('agency:id,name')->whereIn('id', $ids)->whereNotIn('status', self::FINISHED)->orderBy('created_at')->limit(10)->get();

        return $this->ticketList('Tickets close to missing their time', 'Oldest first', $tickets, 'No open ticket is close to its time limit.', 'warning');
    }

    /** A checklist for last month, counted by plain rules: what still needs an administrator before the month can be closed and paid. */
    private function monthEnd(): array
    {
        $month = $this->today()->subMonthNoOverflow();
        $period = $month->format('Y-m');
        $from = $month->startOfMonth()->toDateString();
        $to = $month->endOfMonth()->toDateString();
        $corrections = DB::table('attendance_corrections')->where('status', 'pending')->whereBetween('work_date', [$from, $to])->count();
        $leave = DB::table('leave_requests')->where('status', 'pending')->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->count();
        $closed = DB::table('attendance_month_closes')->where('month', $period)->whereNull('reopened_by')->whereNotNull('closed_by')->exists();
        $employees = DB::table('users')->where('role', 'employee')->where('is_active', true)->count();
        $invoiced = DB::table('salary_invoices')->where('month', $period)->count();

        $items = [
            ['title' => $corrections === 0 ? 'Attendance corrections: none waiting' : "Attendance corrections waiting: {$corrections}", 'tone' => $corrections === 0 ? 'success' : 'warning', 'href' => '/admin/attendance'],
            ['title' => $leave === 0 ? 'Leave requests: none waiting' : "Leave requests waiting: {$leave}", 'tone' => $leave === 0 ? 'success' : 'warning', 'href' => '/admin/attendance'],
            ['title' => $closed ? 'The month is closed' : 'The month is not closed yet', 'tone' => $closed ? 'success' : 'warning', 'href' => '/admin/attendance'],
            ['title' => $closed ? "Salary invoices issued: {$invoiced} of {$employees} employees" : 'Salary invoices: close the month first', 'tone' => $closed && $invoiced < $employees ? 'warning' : ($closed ? 'success' : null), 'href' => '/admin/attendance'],
        ];

        return [
            'title' => 'Month end: '.$month->format('F Y'),
            'blocks' => [$this->listBlock('Checklist', $items)],
            'empty_message' => null,
        ];
    }

    private function agenciesAttention(): array
    {
        $today = $this->today();
        $ending = DB::table('agency_contracts as c')->join('agencies as a', 'a.id', '=', 'c.agency_id')->whereIn('c.status', ['trial', 'active', 'paused'])
            ->whereNotNull('c.end_date')->whereDate('c.end_date', '>=', $today->toDateString())->whereDate('c.end_date', '<=', $today->addDays(30)->toDateString())
            ->orderBy('c.end_date')->get(['a.id', 'a.name', 'c.end_date']);
        $late = DB::table('work_items as wi')->join('agencies as a', 'a.id', '=', 'wi.agency_id')->whereIn('wi.status', ProjectReport::OPEN)
            ->whereRaw('DATE(wi.due_date) < ?', [$today->toDateString()])->selectRaw('a.id, a.name, COUNT(*) AS n')->groupBy('a.id', 'a.name')->havingRaw('COUNT(*) >= 3')->orderByDesc('n')->get();

        return [
            'title' => 'Agencies that need attention',
            'blocks' => array_values(array_filter([
                $ending->isEmpty() ? null : $this->listBlock('Contract ends within 30 days', $ending->map(fn (object $r): array => ['title' => $r->name, 'meta' => 'Ends '.$this->date((string) $r->end_date), 'tone' => 'warning', 'href' => "/admin/agencies/{$r->id}"])->all()),
                $late->isEmpty() ? null : $this->listBlock('Three or more overdue projects', $late->map(fn (object $r): array => ['title' => $r->name, 'meta' => "{$r->n} overdue", 'tone' => 'danger', 'href' => "/admin/agencies/{$r->id}"])->all()),
            ])),
            'empty_message' => $ending->isEmpty() && $late->isEmpty() ? 'No agency needs attention right now.' : null,
        ];
    }

    public function answer(string $key, User $user, array $params): ?array
    {
        $scope = ReportScope::fromUser($user);

        return match ($key) {
            'admin_platform_overview' => $this->overview($scope),
            'admin_overdue_projects' => $this->overdue(),
            'admin_unassigned_employees' => $this->unassigned(),
            'admin_over_capacity' => $this->overCapacity($scope),
            'admin_top_agencies' => $this->topAgencies($scope),
            'admin_on_call' => $this->onCall(),
            'admin_urgent_unanswered' => $this->urgentUnanswered(),
            'admin_sla_risk' => $this->slaRisk(),
            'admin_unassigned_tickets' => $this->unassignedTickets(),
            'admin_agencies_attention' => $this->agenciesAttention(),
            'admin_month_end' => $this->monthEnd(),
            default => null,
        };
    }

    private function overview(ReportScope $scope): array
    {
        $today = $this->today();
        $o = (new OverviewReport())->run($this->filters($today->subDays(29), $today), $scope);
        $open = $o['projects']['scheduled'] + $o['projects']['in_progress'];
        $inFlight = array_sum(array_diff_key($o['tickets'], array_flip(['done', 'cancelled'])));

        return [
            'title' => 'Platform overview',
            'blocks' => [
                $this->stats('Last 30 days', [
                    ['label' => 'Active agencies', 'value' => $o['agencies']['active'] ?? 0, 'hint' => ($o['agencies']['suspended'] ?? 0).' suspended'],
                    ['label' => 'Open projects', 'value' => $open, 'hint' => $o['projects']['completed'].' completed'],
                    ['label' => 'Overdue projects', 'value' => $o['overdue_projects'], 'tone' => $o['overdue_projects'] > 0 ? 'danger' : 'success'],
                    ['label' => 'Completion rate', 'value' => $this->percent($o['completion_rate'])],
                    ['label' => 'Tickets in flight', 'value' => $inFlight],
                    ['label' => 'Available employees', 'value' => $o['employees']['available'] ?? 0, 'hint' => ($o['employees']['held'] ?? 0).' held'],
                ]),
            ],
        ];
    }

    private function overdue(): array
    {
        $rows = DB::table('work_items as wi')
            ->leftJoin('agencies as ag', 'ag.id', '=', 'wi.agency_id')
            ->leftJoin('users as em', 'em.id', '=', 'wi.employee_id')
            ->whereIn('wi.status', ProjectReport::OPEN)
            ->whereRaw('DATE(wi.due_date) < ?', [$this->today()->toDateString()])
            ->orderBy('wi.due_date')->orderBy('wi.id')
            ->limit(10)
            ->get(['wi.id', 'wi.title', 'wi.due_date', 'ag.name as agency', 'em.name as employee']);

        return [
            'title' => 'Overdue projects',
            'blocks' => [$this->listBlock('Most late first', $rows->map(fn (object $r): array => [
                'title' => $r->title,
                'subtitle' => trim(($r->agency ?? 'No agency').' · '.($r->employee ?? 'Unassigned')),
                'meta' => $this->daysLate((string) $r->due_date).' days late',
                'tone' => 'danger',
                'href' => "/admin/projects/{$r->id}",
            ])->all())],
            'empty_message' => $rows->isEmpty() ? 'No project is overdue. Every open project is within its due date.' : null,
        ];
    }

    private function unassigned(): array
    {
        $data = (new AssignmentReport())->unassigned();

        return [
            'title' => 'Unassigned employees',
            'blocks' => [
                $this->stats('Right now', [['label' => 'Unassigned', 'value' => $data['unassigned_count']]]),
                $this->listBlock('Employees', array_map(fn (array $e): array => ['title' => $e['name'], 'href' => "/admin/employees/{$e['id']}"], $data['unassigned_employees'])),
            ],
            'empty_message' => $data['unassigned_count'] === 0 ? 'Every active employee is held by an agency.' : null,
        ];
    }

    private function overCapacity(ReportScope $scope): array
    {
        [$from, $to] = $this->week();
        $report = (new EmployeeUtilizationReport())->run($this->filters($from, $to, ['sort' => 'scheduled_hours', 'direction' => 'desc']), $scope);
        $over = array_values(array_filter($report['rows'], fn (array $r): bool => ($r['utilization'] ?? 0) > 90));

        return [
            'title' => 'Over capacity this week',
            'blocks' => [$this->progress($this->weekLabel(), array_map(
                fn (array $r): array => $this->progressItem($r['name'], $r['scheduled_hours'], $r['capacity_hours'], "/admin/employees/{$r['id']}"),
                $over
            ))],
            'empty_message' => $over === [] ? 'Nobody is scheduled above 90% of their week.' : null,
        ];
    }

    private function topAgencies(ReportScope $scope): array
    {
        $today = $this->today();
        $report = (new AgencySummaryReport())->run($this->filters($today->startOfMonth(), $today, ['sort' => 'scheduled_hours', 'direction' => 'desc', 'per_page' => 5]), $scope);
        $rows = array_values(array_filter($report['rows'], fn (array $r): bool => $r['scheduled_hours'] > 0 || $r['open_projects'] > 0));

        return [
            'title' => 'Agencies by scheduled work this month',
            'blocks' => [$this->table('Top five', ['Agency', 'Scheduled', 'Open projects', 'Employees held'], array_map(
                fn (array $r): array => [$r['name'], $this->hours($r['scheduled_hours']), $r['open_projects'], $r['employees_held']],
                $rows
            ))],
            'empty_message' => $rows === [] ? 'No agency has scheduled work this month yet.' : null,
        ];
    }
}
