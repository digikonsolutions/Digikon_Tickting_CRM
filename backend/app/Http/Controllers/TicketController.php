<?php

namespace App\Http\Controllers;

use App\Services\TicketHealth;
use App\Enums\Role;
use App\Http\Controllers\Concerns\GuardsProjectAccess;
use App\Http\Requests\AssignTicketRequest;
use App\Http\Requests\DuplicateTicketRequest;
use App\Http\Requests\ListAdminTicketsRequest;
use App\Http\Requests\ReorderTicketsRequest;
use App\Http\Requests\StoreTicketCommentRequest;
use App\Http\Requests\StoreTicketRequest;
use App\Http\Requests\UpdateTicketRequest;
use App\Http\Requests\UpdateTicketStatusRequest;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketEvent;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\ActivityLogger;
use App\Services\AgencySide;
use App\Services\Attachments\AttachmentPresenter;
use App\Services\TicketAccess;
use App\Services\TicketDetailsService;
use App\Services\TicketEventRecorder;
use App\Services\TicketMover;
use App\Services\TicketPlanner;
use App\Services\TicketWorkflow;
use App\Services\TimeTracker;
use App\Services\WorkflowNotificationService;
use App\Services\WorkItemScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketController extends Controller
{
    use GuardsProjectAccess;

    private const COMMENT_LIMIT = 200;

    public function index(Request $request, WorkItem $workItem): JsonResponse
    {
        $this->authorizeProject($request->user(), $workItem);

        return response()->json([
            'tickets' => $workItem->tickets()
                ->with(['agency', 'allocations', 'creator', 'latestStatusEvent', 'pendingHoursRequest', 'workItem.assignment', 'detail', 'projectService'])
                ->withCount(['comments' => $this->commentVisibility($request->user())])
                ->withSum(['timeEntries as logged_minutes' => fn ($query) => $query->whereNotNull('minutes')], 'minutes')
                ->orderBy('position')
                ->orderBy('id')
                ->get()
                ->map(fn (Ticket $ticket): array => $this->ticketPayload($ticket, $request->user()))
                ->values(),
        ]);
    }

    public function store(
        StoreTicketRequest $request,
        WorkItem $workItem,
        TicketPlanner $planner,
        TicketEventRecorder $recorder
    ): JsonResponse {
        $user = $request->user();
        // New tickets are allowed on completed projects too (follow-up work). A ticket added to an
        // open project never changes its status; one added to a completed project reopens it (see
        // reopenCompletedProjectForFollowUp) so the new ticket actually gets real, future work days
        // instead of being squeezed into the project's already-past schedule window.
        $this->authorizeProject($user, $workItem, requireOpen: true, requireActiveAssignment: true, allowCompleted: true);
        $data = $request->validated();
        $order = $data['work_order'] ?? null;
        $helped = [$data['suggestion_id'] ?? null, $data['draft_id'] ?? null];
        unset($data['work_order'], $data['suggestion_id'], $data['draft_id']);

        return $this->createTicket($workItem, $user, $data, $order, $planner, $recorder, $helped);
    }

    /**
     * A copy of a ticket in the same project: same text, hours and work order (the checklist starts undone; delivery,
     * blocked state and review are not copied). It is planned like any new ticket, so the project's hours and the
     * employee's capacity apply.
     */
    public function duplicate(
        DuplicateTicketRequest $request,
        WorkItem $workItem,
        Ticket $ticket,
        TicketPlanner $planner,
        TicketEventRecorder $recorder,
        TicketDetailsService $details
    ): JsonResponse {
        $user = $request->user();
        $this->authorizeProject($user, $workItem, requireOpen: true, requireActiveAssignment: true, allowCompleted: true);
        abort_unless($ticket->work_item_id === $workItem->id, 404);
        $input = $request->validated();

        return $this->createTicket($workItem, $user, [
            'title' => $input['title'] ?? mb_substr('Copy of '.$ticket->title, 0, 160),
            'description' => $ticket->description,
            'estimated_hours' => $input['estimated_hours'] ?? $ticket->estimated_hours,
            'priority' => $ticket->priority,
            'service_type' => $ticket->service_type,
            'project_service_id' => $ticket->project_service_id,
            'details' => $ticket->details,
        ], $details->copyOrder($ticket), $planner, $recorder);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $order
     * @param  array{0?: int|string|null, 1?: int|string|null}  $helped  the suggestion and draft ids shown while writing it
     */
    protected function createTicket(WorkItem $workItem, User $user, array $data, ?array $order, TicketPlanner $planner, TicketEventRecorder $recorder, array $helped = []): JsonResponse
    {
        $ticket = DB::transaction(function () use ($workItem, $user, $data, $order, $planner, $recorder): Ticket {
            $this->lockActiveProjectAssignment($workItem);
            $lockedWorkItem = WorkItem::query()->lockForUpdate()->findOrFail($workItem->id);
            $this->ensureOpenProject($lockedWorkItem, allowCompleted: true);

            if ($lockedWorkItem->status === 'completed') {
                app(\App\Services\PlanHours::class)->guard((int) $lockedWorkItem->agency_id, $lockedWorkItem->id, 'estimated_hours', fn () => $this->reopenCompletedProjectForFollowUp($lockedWorkItem, (float) $data['estimated_hours'], $user));
            }

            $agency = Agency::query()->lockForUpdate()->findOrFail($lockedWorkItem->agency_id);
            $nextNumber = $agency->ticket_sequence + 1;
            $agency->update(['ticket_sequence' => $nextNumber]);

            $position = ((int) $lockedWorkItem->tickets()->max('position')) + 1;

            $ticket = $lockedWorkItem->tickets()->create([
                ...$data,
                'agency_id' => $agency->id,
                'number' => $nextNumber,
                'ref' => app(\App\Services\Support\TicketNumberGenerator::class)->next(),
                'created_by' => $user->id,
                'position' => $position,
                'priority' => $data['priority'] ?? 'normal',
                'status' => 'todo',
            ]);
            // The work order is information only: it never touches hours, position, status or the planner below.
            if ($order !== null) {
                app(TicketDetailsService::class)->save($ticket, $order);
            }

            $planner->plan($lockedWorkItem, $ticket->id, [
                'type' => 'ticket_created',
                'ticket_id' => $ticket->id,
                'ticket_key' => $ticket->key,
                'actor' => $user,
                ...$this->causedBy($user),
            ]);
            $recorder->record($ticket, 'created', [], $user);

            return $ticket;
        });

        // A new ticket is proposed on its own; a confirmed project and its confirmed tickets stay as they are.
        app(\App\Services\TimelineReview::class)->proposeTicket($ticket->fresh(), $workItem->fresh(), $user);
        // Keeping score is never a reason to fail a ticket that now exists.
        rescue(fn () => app(\App\Services\SuggestionOutcomes::class)->made($user, $ticket->fresh(), $workItem,
            isset($helped[0]) ? (int) $helped[0] : null, isset($helped[1]) ? (int) $helped[1] : null));

        return response()->json([
            'ticket' => $this->ticketPayload($ticket->fresh()->load(['agency', 'allocations', 'creator']), $user),
        ], 201);
    }

    public function update(
        UpdateTicketRequest $request,
        Ticket $ticket,
        TicketPlanner $planner,
        TicketEventRecorder $recorder
    ): JsonResponse {
        $user = $request->user();
        $this->refuseSupportTicket($ticket);
        $workItem = $ticket->workItem;
        $this->authorizeProject($user, $workItem, requireOpen: true, requireActiveAssignment: true);
        abort_unless(! in_array($ticket->status, ['done', 'cancelled'], true), 422, 'This ticket is already closed.');
        $data = $request->validated();
        $order = $data['work_order'] ?? null;
        unset($data['work_order']);
        // Another service makes the old answers meaningless: they go unless new ones are sent with it.
        if (array_key_exists('service_type', $data) && $data['service_type'] !== $ticket->service_type && ! array_key_exists('details', $data)) {
            $data['details'] = null;
        }

        $rescheduled = [];
        DB::transaction(function () use ($ticket, $workItem, $data, $order, $planner, $user, $recorder, &$rescheduled): void {
            $this->lockActiveProjectAssignment($workItem);
            $lockedWorkItem = WorkItem::query()->lockForUpdate()->findOrFail($workItem->id);
            $this->ensureOpenProject($lockedWorkItem);
            $lockedTicket = $lockedWorkItem->tickets()->lockForUpdate()->findOrFail($ticket->id);
            // Checked again under the lock: it may have been closed since the first check.
            abort_unless(! in_array($lockedTicket->status, ['done', 'cancelled'], true), 422, 'This ticket is already closed.');

            $changes = [];
            foreach (['title', 'description', 'estimated_hours', 'priority'] as $field) {
                if (array_key_exists($field, $data)) {
                    $oldVal = $lockedTicket->{$field};
                    $newVal = $data[$field];
                    if ($field === 'estimated_hours') {
                        $oldVal = number_format((float) $oldVal, 2, '.', '');
                        $newVal = number_format((float) $newVal, 2, '.', '');
                    }
                    if ((string) $oldVal !== (string) $newVal) {
                        $changes[$field] = ['from' => $oldVal, 'to' => $newVal];
                    }
                }
            }

            if ($lockedTicket->helper_id !== null && array_key_exists('estimated_hours', $data) && abs((float) $data['estimated_hours'] - (float) $lockedTicket->estimated_hours) >= 0.005) {
                throw ValidationException::withMessages(['estimated_hours' => 'Another person is helping with this ticket, so its hours cannot change right now.']);
            }
            $lockedTicket->update($data);
            if ($order !== null) {
                app(TicketDetailsService::class)->save($lockedTicket, $order);
            }

            if (! empty($changes)) {
                $recorder->record($lockedTicket, 'updated', ['changes' => $changes], $user);
            }

            $rescheduled = $planner->plan($lockedWorkItem, $lockedTicket->id, [
                'type' => 'ticket_updated',
                'ticket_id' => $lockedTicket->id,
                'ticket_key' => $lockedTicket->key,
                'actor' => $user,
                'actor_name' => $user->name,
            ]);
        });

        return response()->json([
            'ticket' => $this->ticketPayload($ticket->fresh()->load(['agency', 'allocations', 'creator']), $user),
            'rescheduled' => $rescheduled,
        ]);
    }

    /**
     * Give a ticket to another employee of the agency by moving it to that employee's open project. Owners may move any
     * ticket of the agency; clients only the ones they created.
     */
    public function assign(AssignTicketRequest $request, Ticket $ticket, TicketMover $mover): JsonResponse
    {
        $user = $request->user();
        $this->refuseSupportTicket($ticket);
        $source = $ticket->workItem;
        $this->authorizeProject($user, $source, requireOpen: true, requireActiveAssignment: true);
        abort_unless($user->role === Role::AgencyOwner || $ticket->created_by === $user->id, 403, 'You can only give your own tickets to another employee.');

        // Same agency only, and the same 404 for another agency's project as for one that does not exist.
        $target = WorkItem::query()->where('agency_id', $user->agency_id)->find($request->validated('work_item_id'));
        abort_if($target === null, 404);
        $this->authorizeProject($user, $target, requireOpen: true, requireActiveAssignment: true);
        abort_if($target->id === $source->id, 422, 'The ticket is already in that project.');
        abort_if(($reason = TicketMover::blockedReason($ticket)) !== null, 422, $reason);

        $moved = $mover->move($ticket, $target, $user);

        return response()->json([
            'ticket' => $this->ticketPayload($moved->load(['agency', 'allocations', 'creator']), $user),
        ]);
    }

    public function cancel(
        Request $request,
        Ticket $ticket,
        TicketPlanner $planner,
        TicketEventRecorder $recorder
    ): JsonResponse {
        $this->refuseSupportTicket($ticket);
        $workItem = $ticket->workItem;
        $user = $request->user();
        $this->authorizeProject($user, $workItem, requireOpen: true, requireActiveAssignment: true);

        abort_unless(! in_array($ticket->status, ['done', 'cancelled'], true), 422, 'This ticket is already closed.');

        DB::transaction(function () use ($ticket, $workItem, $planner, $user, $recorder): void {
            $this->lockActiveProjectAssignment($workItem);
            $lockedWorkItem = WorkItem::query()->lockForUpdate()->findOrFail($workItem->id);
            $this->ensureOpenProject($lockedWorkItem);
            $lockedTicket = $lockedWorkItem->tickets()->lockForUpdate()->findOrFail($ticket->id);
            abort_unless(! in_array($lockedTicket->status, ['done', 'cancelled'], true), 422, 'This ticket is already closed.');
            // A lent ticket comes home first, so its hours end in the project like any cancelled ticket's.
            app(\App\Services\Manager\TicketLoans::class)->release($lockedTicket, $user);
            $lockedTicket->update(['status' => 'cancelled']);
            $recorder->record($lockedTicket, 'cancelled', ['cause' => 'ticket'], $user);
            app(TimeTracker::class)->stopForTickets([$lockedTicket->id], 'ticket_cancelled');
            $planner->plan($lockedWorkItem, null, [
                'type' => 'ticket_cancelled',
                'ticket_id' => $lockedTicket->id,
                'ticket_key' => $lockedTicket->key,
                'actor' => $user,
                'actor_name' => $user->name,
            ]);
        });

        return response()->json([
            'ticket' => $this->ticketPayload($ticket->fresh()->load(['agency', 'allocations', 'creator']), $user),
        ]);
    }

    public function reorder(
        ReorderTicketsRequest $request,
        WorkItem $workItem,
        TicketPlanner $planner,
        TicketEventRecorder $recorder
    ): JsonResponse {
        $user = $request->user();
        $this->authorizeProject($user, $workItem, requireOpen: true, requireActiveAssignment: true);
        $rescheduled = $this->applyOrder($workItem, $request->validated('ticket_ids'), $user, $planner, $recorder);

        $indexResponse = $this->index($request, $workItem->fresh());
        $responseData = $indexResponse->getData(true);
        $responseData['rescheduled'] = $rescheduled;

        return response()->json($responseData);
    }

    /**
     * Put a project's tickets in the given order and plan their days again.
     *
     * @param  list<int|string>  $ids
     * @return list<array<string, mixed>> the tickets whose days moved
     */
    protected function applyOrder(WorkItem $workItem, array $ids, User $user, TicketPlanner $planner, TicketEventRecorder $recorder): array
    {
        $rescheduled = [];
        DB::transaction(function () use ($workItem, $ids, $planner, $user, $recorder, &$rescheduled): void {
            $this->lockActiveProjectAssignment($workItem);
            $lockedWorkItem = WorkItem::query()->lockForUpdate()->findOrFail($workItem->id);
            $this->ensureOpenProject($lockedWorkItem);
            $tickets = $lockedWorkItem->tickets()->lockForUpdate()->get();
            $actualIds = $tickets->pluck('id')->sort()->values()->all();
            $orderedIds = collect($ids)->map(fn ($id): int => (int) $id)->all();

            if (count($actualIds) !== count($orderedIds) || $actualIds !== collect($orderedIds)->sort()->values()->all()) {
                throw ValidationException::withMessages([
                    'ticket_ids' => 'The ordered ticket IDs must include every ticket in this project exactly once.',
                ]);
            }

            // Compare relative order (stored positions are not necessarily 0-based) so only tickets
            // that actually moved get a `reordered` event.
            $previousOrder = $tickets->sortBy([['position', 'asc'], ['id', 'asc']])->pluck('id')->values()->all();
            foreach ($orderedIds as $position => $ticketId) {
                $t = $tickets->firstWhere('id', $ticketId);
                $from = array_search($ticketId, $previousOrder, true);
                $t->update(['position' => $position]);
                if ($from !== $position) {
                    $recorder->record($t, 'reordered', ['from_position' => $from + 1, 'to_position' => $position + 1], $user);
                }
            }

            $prioritisedTicket = $tickets->firstWhere('id', $orderedIds[0]);
            $rescheduled = $planner->plan($lockedWorkItem, null, [
                'type' => 'reordered',
                'ticket_id' => $prioritisedTicket?->id,
                'ticket_key' => $prioritisedTicket?->key,
                'actor' => $user,
                ...$this->causedBy($user),
            ]);
        });

        return $rescheduled;
    }

    /**
     * A "because ... by {name}" reason is kept on the ticket for everyone to read, so it never names our own staff.
     *
     * @return array{actor_name: string}|array{unnamed: true}
     */
    private function causedBy(User $user): array
    {
        return $user->role->isAgencyRole() ? ['actor_name' => $user->name] : ['unnamed' => true];
    }

    public function mine(Request $request): JsonResponse
    {
        $employee = $request->user();
        $this->ensureActiveEmployeeAgency($employee);
        $tickets = Ticket::query()
            ->with(['agency', 'allocations', 'creator', 'latestStatusEvent', 'workItem.assignment', 'pendingHoursRequest', 'detail', 'projectService'])
            ->withCount(['comments' => $this->commentVisibility($employee)])
            ->withSum(['timeEntries as logged_minutes' => fn ($query) => $query->whereNotNull('minutes')], 'minutes')
            // Their own projects' tickets (including any a helper has now), and tickets lent to them.
            ->where(fn ($query) => $query->where('helper_id', $employee->id)->orWhereHas('workItem', fn ($w) => $w->where('employee_id', $employee->id)))
            ->orderBy('work_item_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (Ticket $ticket): array => $this->ticketPayload($ticket, $employee));

        return response()->json(['tickets' => $tickets, 'capacity' => WorkItemScheduler::capacity(), 'clock' => WorkItemScheduler::clock()]);
    }

    public function updateStatus(
        UpdateTicketStatusRequest $request,
        Ticket $ticket,
        TicketWorkflow $workflow
    ): JsonResponse {
        $employee = $request->user();
        $this->refuseSupportTicket($ticket);
        $this->ensureActiveEmployeeAgency($employee);
        $workItem = $ticket->workItem;
        abort_unless($ticket->workerId() === $employee->id, 404);
        $this->ensureOpenProject($workItem);
        $this->ensureActiveProjectAssignment($workItem);

        $newStatus = $request->validated('status');
        $action = match ($newStatus) {
            'in_progress' => match ($ticket->status) {
                'todo' => 'start',
                'blocked' => 'unblock',
                'changes_requested' => 'restart_work',
                default => null,
            },
            'in_review' => 'send_to_review',
            'done' => 'approve',
            default => null,
        };

        if ($action === null) {
            abort(422, 'This ticket status transition is not allowed.');
        }

        $updatedTicket = $workflow->transition($ticket, $action, null, $employee);

        return response()->json([
            'ticket' => $this->ticketPayload($updatedTicket, $employee),
        ]);
    }

    public function transition(
        Request $request,
        Ticket $ticket,
        TicketWorkflow $workflow
    ): JsonResponse {
        $this->refuseSupportTicket($ticket);
        $data = $request->validate([
            'action' => ['required', 'string'],
            'comment' => ['nullable', 'string', 'max:10000'],
        ]);

        app(\App\Services\Conversation\ClientConversation::class)->screen($request->user(), $ticket, 'comment', 'action', $data['comment'] ?? null);

        $updatedTicket = $workflow->transition(
            $ticket,
            $data['action'],
            $data['comment'] ?? null,
            $request->user()
        );

        return response()->json([
            'ticket' => $this->ticketPayload($updatedTicket, $request->user()),
        ]);
    }

    public function adminIndex(ListAdminTicketsRequest $request): JsonResponse
    {
        $filters = $request->validated();

        // Project tickets only. Support-module tickets have no project and live in the support queue.
        $today = \App\Services\AdminTicketQuery::today();
        $tickets = \App\Services\AdminTicketQuery::filtered($filters)
            ->with(['agency.profile.accountManager', 'allocations', 'workItem.agency', 'workItem.assignment', 'workItem.employee', 'helper', 'creator', 'latestStatusEvent', 'pendingHoursRequest', 'detail', 'projectService'])
            ->withCount(['comments' => $this->commentVisibility($request->user())])
            ->withSum(['timeEntries as logged_minutes' => fn ($query) => $query->whereNotNull('minutes')], 'minutes')
            ->when($filters['sort'] ?? null, function ($query, $sort): void {
                // To do first, Done and Cancelled last; inside each status, newest or soonest due first.
                \App\Services\AdminTicketQuery::orderByStatus($query);
                if ($sort === 'recent') {
                    $query->orderByDesc('tickets.created_at')->orderByDesc('tickets.id');
                } else {
                    $query->orderByRaw('CASE WHEN tickets.due_date IS NULL THEN 1 ELSE 0 END')->orderBy('tickets.due_date')->orderBy('tickets.id');
                }
            }, fn ($query) => $query->orderBy('work_item_id')->orderBy('position'))
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'tickets' => collect($tickets->items())->map(function (Ticket $ticket) use ($request, $today): array {
                $worker = $ticket->worker();

                return [
                    ...$this->ticketPayload($ticket, $request->user()),
                    'project_title' => $ticket->workItem?->title ?? $ticket->relatedProject?->title,
                    'agency_name' => \App\Support\StaffPrivacy::agencyName($ticket->workItem?->agency ?? $ticket->agency, $request->user()),
                    // Who is doing the work right now (a helper it was lent to, otherwise the project's employee).
                    'assignee' => $worker ? ['id' => $worker->id, 'name' => $worker->name] : null,
                    // The agency's account manager, who looks after this client relationship.
                    'manager' => ($manager = $ticket->agency?->profile?->accountManager) ? ['id' => $manager->id, 'name' => $manager->name] : null,
                    'created_at' => $ticket->created_at?->toIso8601String(),
                    'completed_at' => \App\Services\AdminTicketQuery::completedAt($ticket)?->toIso8601String(),
                    'is_overdue' => $ticket->due_date !== null
                        && ! in_array($ticket->status, \App\Services\AdminTicketQuery::OPEN_EXCLUDED, true)
                        && $ticket->due_date->toDateString() < $today,
                ];
            }),
            'pagination' => [
                'current_page' => $tickets->currentPage(),
                'last_page' => $tickets->lastPage(),
                'per_page' => $tickets->perPage(),
                'total' => $tickets->total(),
            ],
        ]);
    }

    /**
     * Every ticket across the caller's agency (owner) or across their own projects (client), for the Tickets page.
     * Filters: project_id, client_id (owner only), status, priority, waiting=you, search (title or key), page, per_page.
     */
    public function agencyIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = $this->agencyTicketFilters($request);
        $today = TicketHealth::today();
        $owner = $user->role === Role::AgencyOwner;
        $tickets = $this->agencyTicketQuery($request, $filters)
            ->with($owner ? ['workItem.employee'] : [])
            ->paginate($filters['per_page'] ?? 25);

        $healths = collect($tickets->items())->mapWithKeys(fn (Ticket $ticket): array => [$ticket->id => $this->healthFor($ticket, $today, $owner)])->all();
        // The one thing to do about each ticket is the owner's: clients are shown no actions.
        $actions = $owner ? app(\App\Services\TicketNextAction::class)->forMany($tickets->items(), $healths) : [];

        return response()->json([
            'tickets' => collect($tickets->items())->map(fn (Ticket $ticket): array => [
                ...$this->ticketPayload($ticket, $user),
                'project_id' => $ticket->work_item_id,
                'project_title' => $ticket->workItem?->title ?? $ticket->relatedProject?->title,
                'client_name' => $ticket->workItem?->client?->name ?? $ticket->submitter?->name,
                'assignee' => $owner && $ticket->workItem?->employee ? ['id' => $ticket->workItem->employee->id, 'name' => $ticket->workItem->employee->name] : null,
                'logged_hours' => round((int) ($ticket->logged_minutes ?? 0) / 60, 2),
                'health' => $healths[$ticket->id],
                'next_action' => $actions[$ticket->id] ?? null,
            ])->values(),
            'pagination' => [
                'current_page' => $tickets->currentPage(),
                'last_page' => $tickets->lastPage(),
                'per_page' => $tickets->perPage(),
                'total' => $tickets->total(),
            ],
            // Counts the whole scope (every ticket the viewer may see), regardless of filters or page.
            'summary' => $this->agencyTicketSummary($request, $today, $owner),
            'filter_options' => $this->agencyTicketOptions($request, $owner),
        ]);
    }

    /**
     * The agency's tickets as a download, with the same filters and scope as the list (a client gets only their own
     * projects' tickets): a CSV for Excel, or JSON for the printable report. At most CsvExport::MAX_ROWS rows.
     */
    public function agencyExport(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $user = $request->user();
        $filters = $this->agencyTicketFilters($request, export: true);
        $owner = $user->role === Role::AgencyOwner;
        $today = TicketHealth::today();
        $limit = \App\Services\Reports\CsvExport::MAX_ROWS;
        $tickets = $this->agencyTicketQuery($request, $filters)->with('workItem.employee')->limit($limit + 1)->get();
        $label = fn (?string $value): string => $value ? ucfirst(str_replace('_', ' ', $value)) : '';
        $schedule = ['on_track' => 'On track', 'at_risk' => 'At risk', 'late' => 'Late', 'stuck' => 'Stuck'];
        $rows = $tickets->take($limit)->map(function (Ticket $ticket) use ($today, $owner): array {
            $health = $this->healthFor($ticket, $today, $owner);

            return [
                'key' => $ticket->agency?->ticket_prefix && $ticket->number ? $ticket->agency->ticket_prefix.'-'.$ticket->number : '',
                'title' => $ticket->title,
                'project' => $ticket->workItem?->title,
                'client' => $ticket->workItem?->client?->name,
                'assignee' => $owner ? $ticket->workItem?->employee?->name : null,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'health' => $health['state'] ?? null,
                'health_reason' => $health['reason'] ?? null,
                'health_days' => $health['days'] ?? null,
                'due_date' => $ticket->due_date ? CarbonImmutable::parse($ticket->due_date)->toDateString() : null,
                'estimated_hours' => $ticket->estimated_hours !== null ? (float) $ticket->estimated_hours : null,
                'logged_hours' => round((int) ($ticket->logged_minutes ?? 0) / 60, 2),
                'created_on' => $ticket->created_at?->toDateString(),
                'updated_on' => $ticket->updated_at?->toDateString(),
            ];
        });

        if (($filters['format'] ?? 'csv') === 'json') {
            $agency = $user->agency;
            $brand = \App\Services\AgencyBrandingPresenter::present($agency);

            return response()->json([
                'agency' => ['name' => $brand['display_name'], 'tagline' => $brand['tagline'], 'logo_url' => $brand['logo_url'], 'color' => $brand['primary_color'], 'email' => $brand['support_email']],
                'tickets' => $rows->values(),
                'summary' => $this->agencyTicketSummary($request, $today, $owner),
                // Names for the filters in the report's heading, only for people and projects of this agency.
                'names' => [
                    'client' => $owner && isset($filters['client_id']) ? \App\Models\User::query()->where('agency_id', $agency->id)->whereKey($filters['client_id'])->value('name') : null,
                    'employee' => $owner && isset($filters['employee_id']) ? \App\Models\User::query()->whereKey($filters['employee_id'])
                        ->whereIn('id', WorkItem::query()->where('agency_id', $agency->id)->select('employee_id'))->value('name') : null,
                    'project' => isset($filters['project_id']) ? WorkItem::query()->where('agency_id', $agency->id)->whereKey($filters['project_id'])->value('title') : null,
                ],
                'truncated' => $tickets->count() > $limit,
                'generated_at' => now()->toISOString(),
            ]);
        }

        return \App\Services\Reports\CsvExport::response(
            'tickets-'.now(config('app.timezone'))->format('Y-m-d').'.csv',
            ['Ticket', 'Title', 'Project', 'Client', 'Assigned to', 'Status', 'Priority', 'Schedule', 'Due date', 'Estimated hours', 'Logged hours', 'Created on', 'Last updated'],
            $rows->map(fn (array $r): array => [$r['key'], $r['title'], $r['project'], $r['client'], $r['assignee'], $label($r['status']), $label($r['priority']), $schedule[$r['health']] ?? '', $r['due_date'], $r['estimated_hours'] ?? '', $r['logged_hours'], $r['created_on'], $r['updated_on']])->all(),
            $tickets->count() > $limit,
        );
    }

    /**
     * What a viewer is told about a ticket's schedule. Owners get the full picture; a client only learns whether a ticket is
     * late (never that it is "stuck" or close to its hours, which are the agency's own business).
     *
     * @return array{state: string|null, reason: string|null, days: int|null, percent: int|null}
     */
    private function healthFor(Ticket $ticket, CarbonImmutable $today, bool $owner): array
    {
        $health = TicketHealth::of($ticket, $today);
        if ($owner || $health['state'] === null) {
            return $health;
        }

        return $health['state'] === 'late'
            ? $health
            : ['state' => 'on_track', 'reason' => $health['reason'] === 'waiting_on_you' ? 'waiting_on_you' : null, 'days' => $health['reason'] === 'waiting_on_you' ? $health['days'] : null, 'percent' => null];
    }

    /** @return array<string, mixed> */
    private function agencyTicketFilters(Request $request, bool $export = false): array
    {
        $owner = $request->user()->role === Role::AgencyOwner;

        return $request->validate([
            ...($export ? ['format' => ['sometimes', 'in:csv,json']] : []),
            'project_id' => ['sometimes', 'nullable', 'integer'],
            'client_id' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', 'nullable', 'string', 'in:open,todo,in_progress,in_review,waiting_on_client,changes_requested,blocked,done,cancelled'],
            'priority' => ['sometimes', 'nullable', 'string', 'max:20'],
            'waiting' => ['sometimes', 'nullable', 'in:you'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            // Schedule (TicketHealth) and who does the work are the agency's own view: a client may not filter by them.
            'health' => $owner ? ['sometimes', 'nullable', 'in:on_track,at_risk,late,stuck,attention'] : ['prohibited'],
            'employee_id' => $owner ? ['sometimes', 'nullable', 'integer', 'min:1'] : ['prohibited'],
            'deadline' => ['sometimes', 'nullable', 'in:overdue,today,this_week,later,none'],
            'due_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:due_from'],
            'created_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'created_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:created_from'],
            'sort' => ['sometimes', 'nullable', 'in:updated,oldest,due,title'],
        ]);
    }

    /** Every ticket the viewer may see: their agency's, and for a client only the projects that are theirs. */
    private function agencyTicketScope(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $user = $request->user();
        $isOwner = $user->role === Role::AgencyOwner;

        return Ticket::query()
            ->where('agency_id', $user->agency_id)
            ->whereHas('workItem', fn ($q) => $q->where('agency_id', $user->agency_id)->when(! $isOwner, fn ($q) => $q->where('client_id', $user->id)));
    }

    private function agencyTicketQuery(Request $request, array $filters): \Illuminate\Database\Eloquent\Builder
    {
        $user = $request->user();
        $isOwner = $user->role === Role::AgencyOwner;
        $search = trim((string) ($filters['search'] ?? ''));
        $today = TicketHealth::today()->toDateString();
        $weekEnd = TicketHealth::today()->addDays(7)->toDateString();
        $closed = TicketHealth::CLOSED;
        $sort = $filters['sort'] ?? 'updated';

        return $this->agencyTicketScope($request)
            ->with(['agency', 'allocations', 'workItem.agency', 'workItem.assignment', 'workItem.client', 'creator', 'latestStatusEvent', 'pendingHoursRequest', 'detail', 'projectService'])
            ->withCount(['comments' => $this->commentVisibility($user)])
            ->withSum(['timeEntries as logged_minutes' => fn ($query) => $query->whereNotNull('minutes')], 'minutes')
            ->withMax('timeEntries as last_time_at', 'created_at')
            ->withMax('comments as last_comment_at', 'created_at')
            ->when(($filters['project_id'] ?? null) !== null, fn ($q) => $q->whereHas('workItem', fn ($w) => $w->whereKey($filters['project_id'])))
            ->when($isOwner && ($filters['client_id'] ?? null) !== null, fn ($q) => $q->whereHas('workItem', fn ($w) => $w->where('client_id', $filters['client_id'])))
            ->when($isOwner && ($filters['employee_id'] ?? null) !== null, fn ($q) => $q->whereHas('workItem', fn ($w) => $w->where('employee_id', $filters['employee_id'])))
            ->when($filters['status'] ?? null, fn ($query, $status) => match ($status) {
                'open' => $query->whereNotIn('status', $closed),
                'in_progress' => $query->whereIn('status', ['in_progress', 'in_internal_review']),
                default => $query->where('status', $status),
            })
            ->when($filters['priority'] ?? null, fn ($query, $priority) => $query->where('priority', $priority))
            ->when(($filters['waiting'] ?? null) === 'you', fn ($query) => $query->whereIn('status', TicketHealth::WAITING))
            ->when($isOwner ? ($filters['health'] ?? null) : null, fn ($query, $health) => TicketHealth::apply($query, $health))
            // Deadlines only mean something for open work.
            ->when($filters['deadline'] ?? null, fn ($query, $deadline) => match ($deadline) {
                'overdue' => $query->whereNotIn('status', $closed)->whereDate('due_date', '<', $today),
                'today' => $query->whereNotIn('status', $closed)->whereDate('due_date', $today),
                'this_week' => $query->whereNotIn('status', $closed)->whereDate('due_date', '>=', $today)->whereDate('due_date', '<=', $weekEnd),
                'later' => $query->whereNotIn('status', $closed)->whereDate('due_date', '>', $weekEnd),
                'none' => $query->whereNull('due_date'),
            })
            ->when($filters['due_from'] ?? null, fn ($query, $date) => $query->whereDate('due_date', '>=', $date))
            ->when($filters['due_to'] ?? null, fn ($query, $date) => $query->whereDate('due_date', '<=', $date))
            ->when($filters['created_from'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['created_to'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(function ($q) use ($like, $search): void {
                    $q->where('title', 'like', $like);
                    $hyphen = strrpos($search, '-');
                    if ($hyphen !== false && ctype_digit(substr($search, $hyphen + 1))) {
                        $q->orWhere(fn ($sub) => $sub->where('number', (int) substr($search, $hyphen + 1))
                            ->whereHas('agency', fn ($a) => $a->where('ticket_prefix', substr($search, 0, $hyphen))));
                    }
                });
            })
            ->when($sort === 'oldest', fn ($q) => $q->orderBy('created_at')->orderBy('id'))
            ->when($sort === 'due', fn ($q) => $q->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id'))
            ->when($sort === 'title', fn ($q) => $q->orderBy('title')->orderBy('id'))
            ->orderByDesc('updated_at')->orderByDesc('id');
    }

    /**
     * Tab and KPI numbers for the whole scope. A client is told nothing about schedule problems other than late.
     *
     * @return array<string, int>
     */
    private function agencyTicketSummary(Request $request, CarbonImmutable $today, bool $owner): array
    {
        $scope = fn () => $this->agencyTicketScope($request);
        $open = fn () => $scope()->whereNotIn('status', TicketHealth::CLOSED);
        $day = $today->toDateString();
        $count = fn (string $health): int => TicketHealth::apply($scope(), $health, $today)->count();

        return [
            'total' => $scope()->count(),
            'open' => $open()->count(),
            'waiting' => $scope()->whereIn('status', TicketHealth::WAITING)->count(),
            // How many of them have waited past the owner's own review target (TicketHealth::REVIEW_TARGET_DAYS).
            'waiting_overdue' => $owner ? TicketHealth::reviewOverdue($scope(), $today)->count() : 0,
            'late' => $count('late'),
            'stuck' => $owner ? $count('stuck') : 0,
            'at_risk' => $owner ? $count('at_risk') : 0,
            'on_track' => $owner ? $count('on_track') : $open()->count() - $count('late'),
            'due_this_week' => $open()->whereDate('due_date', '>=', $day)->whereDate('due_date', '<=', $today->addDays(7)->toDateString())->count(),
            'done' => $scope()->where('status', 'done')->count(),
            'done_this_week' => $scope()->where('status', 'done')->where('updated_at', '>=', $today->startOfWeek())->count(),
        ];
    }

    /**
     * Who and what can be picked in the filters, for this viewer's scope: its projects, the agency's clients and the people
     * on its projects (with their open tickets), busiest first.
     *
     * @return array<string, mixed>
     */
    private function agencyTicketOptions(Request $request, bool $owner): array
    {
        $user = $request->user();
        $projects = WorkItem::query()->where('agency_id', $user->agency_id)->when(! $owner, fn ($q) => $q->where('client_id', $user->id))
            ->orderBy('title')->limit(200)->get(['id', 'title', 'client_id', 'employee_id']);
        if (! $owner) {
            return ['projects' => $projects->map(fn ($p): array => ['id' => $p->id, 'title' => $p->title])->values(), 'clients' => [], 'employees' => []];
        }
        $openByEmployee = Ticket::query()->where('tickets.agency_id', $user->agency_id)->whereNotIn('tickets.status', TicketHealth::CLOSED)
            ->join('work_items', 'work_items.id', '=', 'tickets.work_item_id')->whereNotNull('work_items.employee_id')
            ->selectRaw('work_items.employee_id AS employee_id, COUNT(*) AS n')->groupBy('work_items.employee_id')->pluck('n', 'employee_id');

        return [
            'projects' => $projects->map(fn ($p): array => ['id' => $p->id, 'title' => $p->title])->values(),
            'clients' => \App\Models\User::query()->where('agency_id', $user->agency_id)->where('role', Role::AgencyClient->value)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name])->values(),
            'employees' => \App\Models\User::query()->whereIn('id', $projects->pluck('employee_id')->filter()->unique())->orderBy('name')->get(['id', 'name'])
                ->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name, 'open' => (int) ($openByEmployee[$u->id] ?? 0)])
                ->sortBy([['open', 'desc'], ['name', 'asc']])->values(),
        ];
    }

    /**
     * Tickets in the caller's agency that are waiting on the client (review or a question),
     * longest-waiting first. Limited to 5 for the dashboard card; `total` is the full count.
     */
    public function attention(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Ticket::query()
            ->where('agency_id', $user->agency_id)
            ->whereIn('status', ['in_review', 'waiting_on_client'])
            ->whereHas('workItem', fn ($q) => $q->whereIn('status', ['scheduled', 'in_progress']));

        $tickets = (clone $query)
            ->with(['agency', 'allocations', 'creator', 'latestStatusEvent', 'pendingHoursRequest', 'workItem.assignment', 'detail', 'projectService'])
            ->withCount(['comments' => $this->commentVisibility($user)])
            ->withSum(['timeEntries as logged_minutes' => fn ($query) => $query->whereNotNull('minutes')], 'minutes')
            ->orderBy(
                TicketEvent::query()
                    ->select('created_at')
                    ->whereColumn('ticket_events.ticket_id', 'tickets.id')
                    ->where('type', 'status_changed')
                    ->orderByDesc('id')
                    ->limit(1)
            )
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->map(fn (Ticket $ticket): array => [
                ...$this->ticketPayload($ticket, $user),
                'project_title' => $ticket->workItem?->title ?? $ticket->relatedProject?->title,
            ])
            ->values();

        return response()->json(['tickets' => $tickets, 'total' => $query->count()]);
    }

    public function comment(
        StoreTicketCommentRequest $request,
        Ticket $ticket,
        TicketEventRecorder $recorder
    ): JsonResponse {
        $user = $request->user();
        $this->authorizeComments($user, $ticket);

        $conversation = app(\App\Services\Conversation\ClientConversation::class);
        $isInternal = (bool) ($request->validated('is_internal') ?? false);
        if ($isInternal) {
            abort_if($conversation->isManager($user, $ticket) && ! app(TicketAccess::class)->canSeeInternal($user, $ticket), 403, 'Account managers write to the client conversation.');
            abort_unless(
                in_array($user->role, [Role::Admin, Role::Employee], true),
                403,
                'Only employees and administrators can create internal comments.'
            );
        }

        $comment = $conversation->send($ticket, $user, $request->validated('body'), $isInternal, $request->validated('topic'));
        if ($comment === null) {
            return response()->json(['held' => true, 'message' => 'Your message is waiting for the account manager to check it, because it may contain contact details.'], 202);
        }

        return response()->json(['comment' => $this->commentPayload($comment, $user)], 201);
    }

    /**
     * Latest 200 comments, oldest first, plus the total number of comments on the ticket.
     */
    public function comments(Request $request, Ticket $ticket): JsonResponse
    {
        $this->authorizeComments($request->user(), $ticket);

        $user = $request->user();
        $canViewInternal = app(TicketAccess::class)->canSeeInternal($user, $ticket);

        $commentsQuery = $ticket->comments()
            ->with('user')
            ->when(! $canViewInternal, fn ($query) => $query->where('is_internal', false));

        $comments = (clone $commentsQuery)
            ->orderByDesc('id')
            ->limit(self::COMMENT_LIMIT)
            ->get()
            ->reverse()
            ->values();

        return response()->json([
            'comments' => $comments->map(fn (TicketComment $comment): array => $this->commentPayload($comment, $request->user()))->values(),
            'total' => $commentsQuery->count(),
        ]);
    }

    public function showByKey(Request $request, string $key): JsonResponse
    {
        $lastHyphenPos = strrpos($key, '-');
        abort_if($lastHyphenPos === false, 404);

        $prefix = substr($key, 0, $lastHyphenPos);
        $numberStr = substr($key, $lastHyphenPos + 1);
        abort_unless(ctype_digit($numberStr), 404);

        $agency = Agency::query()->where('ticket_prefix', $prefix)->first();
        abort_unless($agency !== null, 404);

        $ticket = Ticket::query()
            ->with(['agency', 'allocations', 'creator', 'latestStatusEvent', 'pendingHoursRequest', 'workItem.agency', 'workItem.assignment', 'workItem.ghlBrief', 'detail'])
            ->where('agency_id', $agency->id)
            ->where('number', (int) $numberStr)
            ->first();

        abort_unless($ticket !== null, 404);
        // Tickets from the support module are opened by their ref, on their own screens.
        $this->refuseSupportTicket($ticket);

        $this->authorizeTicketView($request->user(), $ticket);

        $project = $ticket->workItem;
        $timeline = $this->buildTimeline($ticket, $request->user(), 25);

        return response()->json([
            'ticket' => $this->ticketPayload($ticket, $request->user()),
            // The whole work order (internal notes only for admins and the assigned employee).
            'work_order' => app(TicketDetailsService::class)->full($ticket, $request->user()),
            // Linked tickets, resolved only within the same project (the ids were validated on save).
            'related_tickets' => empty($ticket->related_ticket_ids) ? [] : Ticket::query()
                ->with('agency')
                ->where('work_item_id', $ticket->work_item_id)
                ->whereIn('id', $ticket->related_ticket_ids)
                ->orderBy('number')
                ->get()
                ->map(fn (Ticket $related): array => ['id' => $related->id, 'key' => $related->key, 'title' => $related->title, 'status' => $related->status])
                ->values(),
            'project' => [
                'id' => $project->id,
                'title' => $project->title,
                'status' => $project->status,
                'agency_name' => \App\Support\StaffPrivacy::agencyName($project->agency, $request->user()),
                'employee' => $project->employee ? ['id' => $project->employee->id, 'name' => $project->employee->name] : null,
                'ghl_work' => $project->isGhlWork(),
                'ghl_brief' => app(\App\Services\ProjectBriefService::class)->full($project, $request->user()),
            ],
            'timeline' => $timeline,
        ]);
    }

    public function timeline(Request $request, Ticket $ticket): JsonResponse
    {
        $this->authorizeTicketView($request->user(), $ticket);

        $user = $request->user();
        $canViewInternal = app(TicketAccess::class)->canSeeInternal($user, $ticket);

        $paginated = $ticket->events()
            ->when(! $canViewInternal, fn ($query) => $query->where('visibility', '!=', 'internal'))
            ->orderByDesc('id')
            ->cursorPaginate(25);

        $commentIds = collect($paginated->items())->pluck('payload.comment_id')->filter()->all();
        $commentsById = ! empty($commentIds)
            ? TicketComment::whereIn('id', $commentIds)->pluck('body', 'id')
            : collect();

        $attachmentsByEvent = app(AttachmentPresenter::class)->forEvents(collect($paginated->items())->pluck('id'), $canViewInternal, $user, $ticket);
        $items = collect($paginated->items())->map(function (TicketEvent $event) use ($commentsById, $attachmentsByEvent, $user): array {
            $commentBody = isset($event->payload['comment_id']) ? ($commentsById[$event->payload['comment_id']] ?? null) : null;

            return [
                'id' => $event->id,
                'type' => $event->type,
                'actor' => (function () use ($event, $user): array {
                    $a = $this->presentAuthor($user, $event->actor_id, $event->actor_name ?? 'System', $event->actor_role ?? 'system');

                    return ['name' => $a['name'], 'role' => $a['role']];
                })(),
                'visibility' => $event->visibility,
                'created_at' => $event->created_at?->toISOString(),
                'payload' => $event->payload ?? [],
                'comment' => is_string($commentBody) && \App\Support\StaffPrivacy::applies($user) ? \App\Support\StaffPrivacy::redact($commentBody, $user) : $commentBody,
                'attachments' => $attachmentsByEvent[$event->id] ?? [],
            ];
        })->values();

        return response()->json([
            'events' => $items,
            'next_cursor' => $paginated->nextCursor()?->encode(),
            'prev_cursor' => $paginated->previousCursor()?->encode(),
        ]);
    }

    private function buildTimeline(Ticket $ticket, User $user, int $limit = 25): array
    {
        $canViewInternal = app(TicketAccess::class)->canSeeInternal($user, $ticket);

        $events = $ticket->events()
            ->when(! $canViewInternal, fn ($query) => $query->where('visibility', '!=', 'internal'))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $commentIds = $events->pluck('payload.comment_id')->filter()->all();
        $commentsById = ! empty($commentIds)
            ? TicketComment::whereIn('id', $commentIds)->pluck('body', 'id')
            : collect();

        $attachmentsByEvent = app(AttachmentPresenter::class)->forEvents($events->pluck('id'), $canViewInternal, $user, $ticket);

        return $events->map(function (TicketEvent $event) use ($commentsById, $attachmentsByEvent, $user): array {
            $commentBody = isset($event->payload['comment_id']) ? ($commentsById[$event->payload['comment_id']] ?? null) : null;

            return [
                'id' => $event->id,
                'type' => $event->type,
                'actor' => (function () use ($event, $user): array {
                    $a = $this->presentAuthor($user, $event->actor_id, $event->actor_name ?? 'System', $event->actor_role ?? 'system');

                    return ['name' => $a['name'], 'role' => $a['role']];
                })(),
                'visibility' => $event->visibility,
                'created_at' => $event->created_at?->toISOString(),
                'payload' => $event->payload ?? [],
                'comment' => $commentBody,
                'attachments' => $attachmentsByEvent[$event->id] ?? [],
            ];
        })->values()->all();
    }

    public function authorizeTicketView(User $user, Ticket $ticket): void
    {
        app(TicketAccess::class)->authorizeView($user, $ticket);
    }

    /**
     * One rule for reading and writing comments: admins, the ticket's assigned employee, and
     * agency owners/clients of the ticket's (active) agency.
     */
    private function authorizeComments(User $user, Ticket $ticket): void
    {
        if ($ticket->usesLifecycle()) {
            abort_unless(app(TicketAccess::class)->canView($user, $ticket), 403);
            // A support ticket's last word belongs to the support module: it also marks first response, resumes waiting tickets and flags secrets.
            return;
        }
        $workItem = $ticket->workItem;
        $isAdmin = $user->role === Role::Admin;
        $isAssignedEmployee = $user->role === Role::Employee && ($workItem->employee_id === $user->id || $ticket->helper_id === $user->id);
        $isAgencyParticipant = in_array($user->role, [Role::AgencyOwner, Role::AgencyClient], true)
            && $this->canAccessProject($user, $workItem);
        abort_unless($isAdmin || $isAssignedEmployee || $isAgencyParticipant
            || app(\App\Services\Conversation\ClientConversation::class)->isManager($user, $ticket), 403);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Agency users never see who on the platform side wrote something: admin and other internal staff are shown as
     * "{agency display name} Support" with no id and no role.
     *
     * @return array{id: int|null, name: string, role: string}
     */
    private function presentAuthor(User $viewer, ?int $id, string $name, string $role, ?User $author = null): array
    {
        // An employee reads the agency's people as "{alias} (client)": no name, no id.
        if ($author === null && $id !== null && \App\Support\StaffPrivacy::applies($viewer) && in_array($role, ['agency_owner', 'agency_member', 'agency_client'], true)) {
            $author = User::query()->with('agency')->find($id);
        }
        if ($author !== null && ($hidden = \App\Support\StaffPrivacy::agencyPerson($author, $viewer)) !== null) {
            return $hidden;
        }
        if ($viewer->role->isAgencyRole() && $viewer->agency && AgencySide::seesAsSupport($viewer->agency_id, $id, $role)) {
            $brand = \App\Services\AgencyBrandingPresenter::displayName($viewer->agency).' Support';
            // Someone helping on their work is named, marked as our support; everyone else is just support.
            $helps = $id !== null && AgencySide::helps($viewer->agency_id, $id);

            return ['id' => null, 'name' => $helps ? "{$name} ({$brand})" : $brand, 'role' => 'support'];
        }

        return ['id' => $id, 'name' => $name, 'role' => $role];
    }

    /**
     * @return array<string, mixed>
     */
    private function commentPayload(TicketComment $comment, User $viewer): array
    {
        return [
            'id' => $comment->id,
            'ticket_id' => $comment->ticket_id,
            'user' => $this->presentAuthor($viewer, $comment->user->id, $comment->user->name, $comment->user->role->value, $comment->user),
            'body' => \App\Support\StaffPrivacy::applies($viewer) ? \App\Support\StaffPrivacy::redact($comment->body, $viewer) : $comment->body,
            'is_internal' => (bool) $comment->is_internal,
            'topic' => $comment->topic,
            'created_at' => $comment->created_at?->toISOString(),
            'updated_at' => $comment->updated_at?->toISOString(),
        ];
    }


    /**
     * A completed project's own `work_item_allocations` all sit inside its original (now-past) work
     * window, consumed by whatever tickets were done when it completed. Re-running the planner against
     * that pool as-is would place a brand-new follow-up ticket on those same past dates, making it look
     * overdue the instant it is created. Instead: book fresh capacity for the assigned employee starting
     * today, add it to the project's hours and allocation pool, and put the project back `in_progress`
     * so the usual ticket workflow (and project date/hours editing) opens up again.
     */
    private function reopenCompletedProjectForFollowUp(WorkItem $lockedWorkItem, float $newTicketHours, User $actor): void
    {
        $newTotalHours = round((float) $lockedWorkItem->estimated_hours + $newTicketHours, 2);
        $maxHours = (float) config('scheduling.max_project_hours', 180);
        if ($newTotalHours > $maxHours) {
            throw ValidationException::withMessages([
                'estimated_hours' => "Adding this ticket would take the project to {$newTotalHours} h, over the {$maxHours} h limit. Reduce the estimate or edit the project's hours first.",
            ]);
        }

        $employee = User::query()->lockForUpdate()->findOrFail($lockedWorkItem->employee_id);

        // The project's own `work_item_allocations` may still hold more than its done tickets actually
        // used (an owner rarely estimates to the exact hour), and that leftover sits on dates from the
        // original, now-past work window. TicketPlanner assigns a project's pool earliest-date-first, so
        // that leftover would otherwise be handed straight to the new ticket, dating it in the past.
        // Reconcile the pool down to exactly what is still owed (the done tickets' real hours, on their
        // real dates) before adding anything new: no future ticket may ever be backdated into stale slack.
        $consumedByDate = DB::table('ticket_allocations')
            ->join('tickets', 'tickets.id', '=', 'ticket_allocations.ticket_id')
            ->where('tickets.work_item_id', $lockedWorkItem->id)
            ->where('tickets.status', 'done')
            ->whereNull('tickets.helper_id')
            ->selectRaw('ticket_allocations.work_date, SUM(ticket_allocations.hours) AS hours')
            ->groupBy('ticket_allocations.work_date')
            ->get();

        DB::table('work_item_allocations')->where('work_item_id', $lockedWorkItem->id)->where('is_lent', false)->delete();

        foreach ($consumedByDate as $row) {
            DB::table('work_item_allocations')->insert([
                'work_item_id' => $lockedWorkItem->id,
                'employee_id' => $employee->id,
                'work_date' => $row->work_date,
                'hours' => $row->hours,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $scheduler = app(WorkItemScheduler::class);
        $timezone = config('app.timezone');
        $start = CarbonImmutable::now($timezone);
        $searchLimit = $start->addDays(90);
        $requestedUnits = (int) round($newTicketHours * 100);

        $plan = $scheduler->plan($employee, $start, $searchLimit, $requestedUnits);
        abort_if($plan === null, 422, 'Could not find enough availability for this employee in the next 90 days. Try a smaller estimate.');

        foreach ($plan as $slot) {
            DB::table('work_item_allocations')->insert([
                'work_item_id' => $lockedWorkItem->id,
                'employee_id' => $employee->id,
                'work_date' => $slot['work_date'],
                'hours' => WorkItemScheduler::unitsToHours($slot['units']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $newDue = CarbonImmutable::parse(end($plan)['work_date'], $timezone);
        $projectBefore = $lockedWorkItem->status;
        $lockedWorkItem->forceFill([
            'status' => 'in_progress',
            'estimated_hours' => $newTotalHours,
            'due_date' => $newDue->greaterThan($lockedWorkItem->due_date) ? $newDue->toDateString() : $lockedWorkItem->due_date->toDateString(),
        ])->save();

        app(ActivityLogger::class)->projectStatusChanged($actor, $lockedWorkItem, $projectBefore, 'in_progress');
        $projectForNotice = $lockedWorkItem->fresh()->load('client');
        DB::afterCommit(function () use ($projectForNotice, $projectBefore, $actor): void {
            app(WorkflowNotificationService::class)->projectStatusChanged($projectForNotice, $projectBefore, 'in_progress', $actor);
        });
    }


    /**
     * Constraint for counting/listing comments a viewer may see: agency roles never see internal notes.
     */
    private function commentVisibility(?User $viewer): \Closure
    {
        $isAgency = $viewer !== null && in_array($viewer->role, [Role::AgencyOwner, Role::AgencyClient], true);

        return fn ($query) => $isAgency ? $query->where('is_internal', false) : $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function ticketPayload(Ticket $ticket, ?User $viewer = null): array
    {
        $ticket->loadMissing(['agency', 'allocations', 'creator', 'workItem.assignment', 'latestStatusEvent', 'pendingHoursRequest', 'projectService']);

        $loggedMinutes = array_key_exists('logged_minutes', $ticket->getAttributes())
            ? (int) $ticket->logged_minutes
            : (int) $ticket->timeEntries()->whereNotNull('minutes')->sum('minutes');
        $workflow = app(TicketWorkflow::class);
        $allowedActions = $viewer ? $workflow->allowedActions($ticket, $viewer) : [];

        $waitingOn = match ($ticket->status) {
            'in_review', 'waiting_on_client' => 'client',
            'todo', 'in_progress', 'changes_requested' => 'employee',
            'blocked', 'in_internal_review' => 'team',
            default => null,
        };

        $latestStatusEvent = $ticket->latestStatusEvent;

        $waitingSince = $latestStatusEvent?->created_at?->toISOString()
            ?? $ticket->created_at?->toISOString();

        // The latest status change is the one that moved the ticket into its current state, so its
        // linked comment is the reason for blocked / waiting_on_client / changes_requested.
        $statusReason = null;
        if (in_array($ticket->status, ['blocked', 'waiting_on_client', 'changes_requested'], true)) {
            $commentId = $latestStatusEvent?->payload['comment_id'] ?? null;
            if ($commentId) {
                $statusReason = TicketComment::find($commentId)?->body;
            }
        }

        // Who raised it, as this viewer may see them: an agency never learns the name of a manager or other staff member.
        $creator = $ticket->creator === null ? null : ['id' => $ticket->creator->id, 'name' => $ticket->creator->name, 'role' => $ticket->creator->role->value];
        if ($creator !== null && $viewer !== null && $ticket->creator->id !== $ticket->workItem?->employee_id) {
            $creator = $this->presentAuthor($viewer, $creator['id'], $creator['name'], $creator['role'], $ticket->creator);
        }
        // The project's employee is not "support" to the agency, but an agency user who made the ticket is a client to them.
        if ($creator !== null && $viewer !== null && ($hidden = \App\Support\StaffPrivacy::agencyPerson($ticket->creator, $viewer)) !== null) {
            $creator = $hidden;
        }

        // Lent to a helper: who has it now. The helper is not on the project, so they get its name with the ticket.
        $helper = $ticket->helper_id === null ? null : $ticket->helper;
        $isHelper = $helper !== null && $viewer?->id === $helper->id;
        $shown = $helper === null || $viewer === null ? null : $this->presentAuthor($viewer, $helper->id, $helper->name, $helper->role->value);

        return [
            'id' => $ticket->id,
            'key' => $ticket->key,
            'number' => $ticket->number,
            'work_item_id' => $ticket->work_item_id,
            'helper' => $shown === null ? null : ['name' => $shown['name'], 'is_you' => $isHelper],
            ...($isHelper ? ['project_title' => $ticket->workItem?->title, 'agency_name' => \App\Support\StaffPrivacy::agencyName($ticket->agency, $viewer)] : []),
            'created_by' => $creator === null ? $ticket->created_by : $creator['id'],
            'created_by_name' => $creator['name'] ?? null,
            'created_by_role' => $creator['role'] ?? null,
            'creator' => $creator !== null && $creator['id'] !== null ? ['id' => $creator['id'], 'name' => $creator['name']] : null,
            'title' => $ticket->title,
            'description' => $ticket->description,
            'estimated_hours' => $ticket->estimated_hours,
            'priority' => $ticket->priority,
            'service_type' => $ticket->service_type,
            'project_service_id' => $ticket->project_service_id,
            'service' => $ticket->projectService ? ['id' => $ticket->projectService->id, 'key' => $ticket->projectService->service_key, 'label' => $ticket->projectService->label()] : null,
            'remaining_hours' => round(max(0, (float) $ticket->estimated_hours - TimeTracker::hours($loggedMinutes)), 2),
            'details' => $ticket->details,
            'details_summary' => app(TicketDetailsService::class)->summary($ticket),
            'brief' => [
                'steps_to_reproduce' => $ticket->steps_to_reproduce,
                'expected_result' => $ticket->expected_result,
                'actual_result' => $ticket->actual_result,
                'affected_url' => $ticket->affected_url,
                'environment' => $ticket->environment,
                'severity' => $ticket->severity,
                'due_preference' => $ticket->due_preference,
                'related_ticket_ids' => $ticket->related_ticket_ids ?? [],
            ],
            // The agency does not see our own check: to them the ticket is still being worked on.
            'status' => $ticket->status === 'in_internal_review' && $viewer?->role?->isAgencyRole() ? 'in_progress' : $ticket->status,
            'in_internal_review' => $ticket->status === 'in_internal_review',
            'timeline_status' => $ticket->timeline_status,
            'position' => $ticket->position,
            'start_date' => $ticket->start_date?->toDateString(),
            'due_date' => $ticket->due_date?->toDateString(),
            'allowed_actions' => $allowedActions,
            'updated_at' => $ticket->updated_at?->toISOString(),
            // An open request for more hours (the employee's ask, the agency's decision): null when there is none.
            'hours_request' => (function () use ($ticket): ?array {
                $open = $ticket->loadMissing('pendingHoursRequest')->pendingHoursRequest;

                return $open ? ['id' => $open->id, 'hours' => $open->hours, 'reason' => $open->reason, 'created_at' => $open->created_at?->toISOString()] : null;
            })(),
            'waiting_on' => $waitingOn,
            'waiting_since' => $waitingSince,
            'status_reason' => $statusReason,
            'logged_hours' => TimeTracker::hours($loggedMinutes),
            'over_estimate' => (float) $ticket->estimated_hours > 0 && TimeTracker::hours($loggedMinutes) > (float) $ticket->estimated_hours,
            // True only for the assigned employee while their timer runs on this ticket.
            'timer_running' => $viewer !== null
                && app(TicketAccess::class)->isAssignedEmployee($viewer, $ticket)
                && app(TimeTracker::class)->runningFor($viewer)?->ticket_id === $ticket->id,
            'comments_count' => (int) (array_key_exists('comments_count', $ticket->getAttributes())
                ? $ticket->comments_count
                : $ticket->comments()->where($this->commentVisibility($viewer))->count()),
            'schedule' => $ticket->allocations
                ->sortBy('work_date')
                ->map(fn ($allocation): array => [
                    'work_date' => $allocation->work_date->toDateString(),
                    'hours' => $allocation->hours,
                ])->values(),
        ];
    }

    /** The project-ticket endpoints do not apply to support-module tickets (no project, a different workflow). */
    private function refuseSupportTicket(Ticket $ticket): void
    {
        abort_if($ticket->usesLifecycle(), 404, 'This ticket is handled in the support area.');
    }
}
