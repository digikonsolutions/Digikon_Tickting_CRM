<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListAdminTicketsRequest;
use App\Models\Ticket;
use App\Services\AdminTicketQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "What is happening right now" for the admin ticket screen: headline counts, the priority mix, each
 * person's open load, and a CSV report of the tickets in view. Uses the same filters as the list.
 */
class AdminTicketOverviewController extends Controller
{
    private const OPEN_STATUSES = ['todo', 'in_progress', 'in_internal_review', 'in_review', 'waiting_on_client', 'changes_requested', 'blocked'];

    private const EXPORT_LIMIT = 5000;

    private const SUMMARY_PEOPLE = 8;

    public function summary(ListAdminTicketsRequest $request): JsonResponse
    {
        // Status and priority are left out so the cards always show every bucket; clicking one applies it.
        $filters = $request->validated();
        $base = fn () => AdminTicketQuery::filtered($filters, ['status', 'priority', 'overdue', 'due_soon', 'waiting_on', 'period', 'created_from', 'created_to', 'sort']);
        $today = AdminTicketQuery::today();
        $weekAgo = CarbonImmutable::now(config('app.timezone'))->subDays(7);

        $byStatus = $base()->selectRaw('tickets.status as status_key, COUNT(*) as status_count')->groupBy('tickets.status')->pluck('status_count', 'status_key');
        $open = array_sum(array_map(fn ($status) => (int) ($byStatus[$status] ?? 0), self::OPEN_STATUSES));

        $overdue = AdminTicketQuery::overdue($base())->count();
        $dueThisWeek = AdminTicketQuery::dueSoon($base())->count();
        $doneThisWeek = $base()->where('tickets.status', 'done')->where('tickets.updated_at', '>=', $weekAgo)->count();
        $unassigned = AdminTicketQuery::open($base())
            ->whereNull('tickets.helper_id')
            ->whereHas('workItem', fn ($query) => $query->whereNull('employee_id'))
            ->count();

        // Open tickets per priority, with how many of each are overdue.
        $priorityRows = AdminTicketQuery::open($base())
            ->selectRaw('tickets.priority as priority, COUNT(*) as total_count, SUM(CASE WHEN tickets.due_date IS NOT NULL AND tickets.due_date < ? THEN 1 ELSE 0 END) as overdue_count', [$today])
            ->groupBy('tickets.priority')
            ->get()
            ->keyBy('priority');
        $byPriority = collect(AdminTicketQuery::PRIORITIES)->map(fn (string $priority): array => [
            'priority' => $priority,
            'open' => (int) ($priorityRows[$priority]->total_count ?? 0),
            'overdue' => (int) ($priorityRows[$priority]->overdue_count ?? 0),
        ])->values();

        // Open load per person, busiest first. Only the top few travel with the summary; the full list is paged (assignees()).
        $people = $this->assigneeQuery($base(), $today);
        $assigneeRows = (clone $people)->limit(self::SUMMARY_PEOPLE)->get()->map(fn ($row): array => $this->personRow($row))->values();
        $assigneeTotal = DB::query()->fromSub(clone $people, 'people')->count();

        return response()->json([
            'as_of' => CarbonImmutable::now(config('app.timezone'))->toIso8601String(),
            'totals' => [
                'all' => (int) $byStatus->sum(),
                'open' => $open,
                'overdue' => $overdue,
                'due_this_week' => $dueThisWeek,
                'blocked' => (int) ($byStatus['blocked'] ?? 0),
                'waiting_on_client' => (int) (($byStatus['in_review'] ?? 0) + ($byStatus['waiting_on_client'] ?? 0)),
                'in_progress' => (int) ($byStatus['in_progress'] ?? 0),
                'unassigned' => $unassigned,
                'done_this_week' => $doneThisWeek,
                'created_today' => $base()->where('tickets.created_at', '>=', AdminTicketQuery::periodStart('today'))->count(),
                'created_this_week' => $base()->where('tickets.created_at', '>=', AdminTicketQuery::periodStart('week'))->count(),
                'created_this_month' => $base()->where('tickets.created_at', '>=', AdminTicketQuery::periodStart('month'))->count(),
            ],
            'by_status' => collect([...self::OPEN_STATUSES, 'done', 'cancelled'])
                ->map(fn (string $status): array => ['status' => $status, 'count' => (int) ($byStatus[$status] ?? 0)])
                ->values(),
            'by_priority' => $byPriority,
            'by_assignee' => $assigneeRows,
            'assignee_total' => $assigneeTotal,
        ]);
    }

    /**
     * Everyone with open tickets in view, busiest first, paged and searchable by name, so the screen copes with any
     * number of employees.
     */
    public function assignees(ListAdminTicketsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $extra = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'people_page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $base = AdminTicketQuery::filtered($filters, ['status', 'priority', 'overdue', 'due_soon', 'waiting_on', 'period', 'created_from', 'created_to', 'sort', 'employee_id']);
        $people = $this->assigneeQuery($base, AdminTicketQuery::today())
            ->when(trim((string) ($extra['name'] ?? '')) !== '', fn ($query) => $query->where('u.name', 'like', '%'.trim($extra['name']).'%'))
            ->paginate(20, ['*'], 'people_page', $extra['people_page'] ?? 1);

        return response()->json([
            'people' => collect($people->items())->map(fn ($row): array => $this->personRow($row))->values(),
            'pagination' => [
                'current_page' => $people->currentPage(),
                'last_page' => $people->lastPage(),
                'total' => $people->total(),
            ],
        ]);
    }

    /** Open tickets grouped by the person doing the work (a helper it was lent to, otherwise the project's employee). */
    private function assigneeQuery($base, string $today)
    {
        return AdminTicketQuery::open($base)
            ->join('work_items as wi', 'wi.id', '=', 'tickets.work_item_id')
            ->leftJoin('users as u', 'u.id', '=', DB::raw('COALESCE(tickets.helper_id, wi.employee_id)'))
            ->selectRaw("u.id as user_id, u.name as name,
                COUNT(*) as open_count,
                SUM(CASE WHEN tickets.status = 'in_progress' THEN 1 ELSE 0 END) as in_progress_count,
                SUM(CASE WHEN tickets.status IN ('blocked') THEN 1 ELSE 0 END) as blocked_count,
                SUM(CASE WHEN tickets.priority IN ('urgent', 'high') THEN 1 ELSE 0 END) as urgent_high_count,
                SUM(CASE WHEN tickets.due_date IS NOT NULL AND tickets.due_date < ? THEN 1 ELSE 0 END) as overdue_count,
                SUM(tickets.estimated_hours) as estimated_total", [$today])
            ->groupBy('u.id', 'u.name')
            ->orderByDesc('open_count')
            ->orderBy('u.name');
    }

    /** @return array<string, mixed> */
    private function personRow(object $row): array
    {
        return [
            'user' => $row->user_id ? ['id' => (int) $row->user_id, 'name' => $row->name] : null,
            'open' => (int) $row->open_count,
            'in_progress' => (int) $row->in_progress_count,
            'blocked' => (int) $row->blocked_count,
            'high_priority' => (int) $row->urgent_high_count,
            'overdue' => (int) $row->overdue_count,
            'estimated_hours' => round((float) $row->estimated_total, 2),
        ];
    }

    /** The tickets in view (every filter applied) as a CSV report, newest due date first. */
    public function export(ListAdminTicketsRequest $request): StreamedResponse
    {
        $filters = $request->validated();
        $today = AdminTicketQuery::today();
        $query = AdminTicketQuery::filtered($filters)
            ->with(['agency.profile.accountManager', 'workItem.agency', 'workItem.employee', 'helper', 'creator', 'latestStatusEvent'])
            ->withSum(['timeEntries as logged_minutes' => fn ($q) => $q->whereNotNull('minutes')], 'minutes')
            ->tap(fn ($q) => AdminTicketQuery::orderByStatus($q))
            ->when(($filters['sort'] ?? null) === 'recent',
                fn ($q) => $q->orderByDesc('tickets.created_at')->orderByDesc('tickets.id'),
                fn ($q) => $q->orderByRaw('CASE WHEN tickets.due_date IS NULL THEN 1 ELSE 0 END')->orderBy('tickets.due_date'))
            ->limit(self::EXPORT_LIMIT);

        // Cells starting with = + - @ are prefixed so a spreadsheet never runs them as formulas.
        $safe = fn ($value): string => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : (string) $value;
        $filename = 'tickets-report-'.$today.'.csv';

        return response()->streamDownload(function () use ($query, $safe, $today): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Key', 'Title', 'Agency', 'Manager', 'Project', 'Assigned to', 'Priority', 'Status', 'Overdue', 'Due date', 'Estimated hours', 'Logged hours', 'Created by', 'Created', 'Completed']);
            foreach ($query->cursor() as $ticket) {
                /** @var Ticket $ticket */
                $worker = $ticket->worker();
                $isOpen = ! in_array($ticket->status, AdminTicketQuery::OPEN_EXCLUDED, true);
                fputcsv($out, array_map($safe, [
                    $ticket->key,
                    $ticket->title,
                    $ticket->workItem?->agency?->name ?? $ticket->agency?->name,
                    $ticket->agency?->profile?->accountManager?->name ?? '',
                    $ticket->workItem?->title,
                    $worker?->name ?? 'Unassigned',
                    $ticket->priority,
                    str_replace('_', ' ', (string) $ticket->status),
                    $isOpen && $ticket->due_date && $ticket->due_date->toDateString() < $today ? 'yes' : 'no',
                    $ticket->due_date?->toDateString(),
                    $ticket->estimated_hours,
                    round(((int) $ticket->logged_minutes) / 60, 2),
                    $ticket->creator?->name,
                    $ticket->created_at?->toDateString(),
                    AdminTicketQuery::completedAt($ticket)?->toDateString(),
                ]));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
