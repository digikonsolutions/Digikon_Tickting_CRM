<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\StaffCapability;
use App\Services\Support\SupportTicketService;
use App\Services\Support\TicketConversionService;
use App\Services\Support\TicketOperations;
use App\Services\Support\TicketKpis;
use Carbon\CarbonImmutable;
use App\Services\Support\SupportWorkflow;
use App\Services\Support\TicketPresenter;
use App\Services\Support\TicketSearch;
use App\Services\TicketAccess;
use App\Support\TicketStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The staff console API. Capabilities decide who sees the whole queue; an employee with none sees only their own tickets. */
class StaffTicketController extends Controller
{
    public const VIEWS = ['my', 'new', 'unassigned', 'critical', 'waiting_agency', 'waiting_third_party', 'qa', 'resolved', 'reopened', 'all'];

    public function __construct(private TicketSearch $search) {}

    private function scope(User $user): Builder
    {
        $query = Ticket::query()->whereNotNull('ref');
        if (StaffCapability::seesQueue($user)) {
            return $query;
        }

        // Everyone else sees what is theirs: tickets they own or review, and unassigned tickets of their own projects.
        return $query->where(fn (Builder $q) => $q->where('assigned_to_id', $user->id)->orWhere('reviewer_id', $user->id)
            ->orWhere(fn (Builder $p) => $p->whereNull('assigned_to_id')->whereHas('workItem', fn (Builder $w) => $w->where('employee_id', $user->id))));
    }

    private function view(Builder $query, string $view, User $user): Builder
    {
        $open = fn (Builder $b) => $b->whereNotIn('status', [...TicketStatus::stored('resolved'), ...TicketStatus::stored('closed'), ...TicketStatus::stored('rejected')]);

        return match ($view) {
            'my' => $open($query->where('assigned_to_id', $user->id)),
            'new' => $query->where('status', 'new'),
            'unassigned' => $query->whereNull('assigned_to_id')->whereIn('status', ['new', 'triage']),
            'critical' => $open($query->where('priority', 'urgent')),
            'waiting_agency' => $query->whereIn('status', TicketStatus::stored('waiting_agency')),
            'waiting_third_party' => $query->whereIn('status', TicketStatus::stored('waiting_third_party')),
            'qa' => $query->whereIn('status', TicketStatus::stored('qa')),
            'resolved' => $query->whereIn('status', TicketStatus::stored('resolved')),
            'reopened' => $open($query->where('reopened_count', '>', 0)),
            default => $query,
        };
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $f = $request->validate([
            'view' => ['sometimes', Rule::in(self::VIEWS)], 'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'agency_id' => ['sometimes', 'nullable', 'integer'], 'end_client_id' => ['sometimes', 'nullable', 'integer'], 'project_id' => ['sometimes', 'nullable', 'integer'],
            'type' => ['sometimes', 'nullable', 'string', 'max:40'], 'kind' => ['sometimes', 'nullable', Rule::in(['support', 'fulfillment', 'change_request'])],
            'priority' => ['sometimes', 'nullable', Rule::in(['low', 'normal', 'high', 'urgent'])], 'status' => ['sometimes', 'nullable', Rule::in(TicketStatus::LIFECYCLE)],
            'service' => ['sometimes', 'nullable', 'string', 'max:30'], 'assigned_to_id' => ['sometimes', 'nullable', 'integer'], 'team' => ['sometimes', 'nullable', 'string', 'max:40'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort' => ['sometimes', Rule::in(['updated', 'created', 'priority', 'sla'])],
        ]);
        $base = $this->scope($user);
        $counts = [];
        foreach (self::VIEWS as $name) {
            $counts[$name] = $this->view(clone $base, $name, $user)->count();
        }
        $query = $this->search->apply($this->view(clone $base, $f['view'] ?? 'all', $user), $f, true)->with(['agency', 'endClient', 'relatedProject', 'assignee', 'slaClocks']);
        $query = match ($f['sort'] ?? 'updated') {
            // Closest running deadline first (breached ones are the oldest), tickets with no running clock last.
            // Finished includes the older project-ticket statuses (done, cancelled) that read as closed or rejected.
            'sla' => $query->orderByRaw("case when status in ('resolved', 'closed', 'rejected', 'done', 'cancelled') then 1 else 0 end")
                ->orderByRaw("coalesce((select min(due_at) from ticket_sla_clocks c where c.ticket_id = tickets.id and c.met_at is null and c.paused_at is null), '9999-12-31')")->orderByDesc('updated_at'),
            'created' => $query->orderByDesc('created_at'),
            'priority' => $query->orderByRaw("case priority when 'urgent' then 1 when 'high' then 2 when 'normal' then 3 else 4 end")->orderByDesc('updated_at'),
            default => $query->orderByDesc('updated_at'),
        };
        $page = $query->orderByDesc('id')->paginate($f['per_page'] ?? 25);

        return response()->json([
            'tickets' => collect($page->items())->map(fn (Ticket $t): array => TicketPresenter::staffSummary($t, $request->user()))->values(),
            'counts' => $counts,
            'can_dispatch' => StaffCapability::seesQueue($user),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $ref, \App\Services\Ai\SupportCopilot $copilot): JsonResponse
    {
        $ticket = $this->find($request, $ref);

        return response()->json(['ticket' => TicketPresenter::staff($ticket, $request->user()), 'copilot' => ['available' => $copilot->available($request->user())]]);
    }

    /** The support copilot: a summary of the conversation, or a draft reply, for the person to read and use. Sends nothing. */
    public function copilot(Request $request, string $ref, \App\Services\Ai\SupportCopilot $copilot): JsonResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(\App\Services\Ai\SupportCopilot::MODES)]]);

        return response()->json($copilot->run($request->user(), $this->find($request, $ref), $data['mode']));
    }

    public function transition(Request $request, string $ref, SupportWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in(TicketStatus::LIFECYCLE)],
            'assigned_to_id' => ['nullable', 'integer'], 'assigned_team' => ['nullable', 'string', 'max:40'], 'reviewer_id' => ['nullable', 'integer'],
            'waiting_reason' => ['nullable', 'string', 'max:500'], 'follow_up_date' => ['nullable', 'date_format:Y-m-d'],
            'resolution_summary' => ['nullable', 'string', 'max:5000'], 'resolution_category' => ['nullable', Rule::in(array_keys(config('support.resolution_categories')))],
            'root_cause' => ['nullable', 'string', 'max:5000'], 'reason' => ['nullable', 'string', 'max:2000'], 'failure_note' => ['nullable', 'string', 'max:5000'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $ticket = $this->find($request, $ref);
        $ticket = $workflow->transition($ticket, $data['to'], $request->user(), $data);

        return response()->json(['ticket' => TicketPresenter::staff($this->load($ticket), $request->user())]);
    }

    /** "Not mine": the ticket leaves the sender's list, so only a confirmation comes back. */
    public function sendBack(Request $request, string $ref, SupportWorkflow $workflow): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], ['reason.required' => 'Say why it is not yours.']);
        $workflow->returnToDispatch($this->find($request, $ref), $request->user(), $data['reason']);

        return response()->json(['message' => 'The ticket was sent back to the administrators.']);
    }

    public function assign(Request $request, string $ref, SupportTicketService $service): JsonResponse
    {
        $data = $request->validate(['assigned_to_id' => ['sometimes', 'nullable', 'integer'], 'reviewer_id' => ['sometimes', 'nullable', 'integer'], 'assigned_team' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $ticket = $service->assign($this->find($request, $ref), $request->user(), $data);

        return response()->json(['ticket' => TicketPresenter::staff($this->load($ticket), $request->user())]);
    }

    /** "Who should take this?" for the people who route work. Assigns nothing. */
    public function suggestAssignee(Request $request, string $ref, \App\Services\Support\AssigneeSuggestions $suggestions): JsonResponse
    {
        $ticket = $this->find($request, $ref);
        abort_unless(StaffCapability::manages($request->user()), 403, 'Only triage or a delivery manager can assign tickets.');
        abort_unless($ticket->usesLifecycle() && ! in_array($ticket->status, ['resolved', 'closed', 'rejected'], true), 422, 'Only an unfinished support ticket can be assigned.');

        return response()->json($suggestions->suggest($ticket, $request->user()));
    }

    /** Priority, kind and service: the fields triage sets. Each change is audited. */
    public function update(Request $request, string $ref, SupportTicketService $service): JsonResponse
    {
        $data = $request->validate([
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])], 'priority_reason' => ['nullable', 'string', 'max:1000'],
            // An estimate is information only for support work: it never reaches the planner.
            'estimate_hours' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:500'],
            'kind' => ['sometimes', Rule::in(['support', 'fulfillment', 'change_request'])], 'service' => ['sometimes', 'nullable', Rule::in(array_keys(config('support.services')))],
        ]);
        $ticket = $this->find($request, $ref);
        if (isset($data['priority'])) {
            $service->changePriority($ticket, $request->user(), $data['priority'], $data['priority_reason'] ?? null);
        }
        if (array_key_exists('estimate_hours', $data) && $ticket->work_item_id === null) {
            abort_unless(StaffCapability::has($request->user(), 'builder', 'triage', 'delivery_manager'), 403);
            $ticket->forceFill(['estimated_hours' => $data['estimate_hours']])->save();
        }
        if (array_key_exists('kind', $data) || array_key_exists('service', $data)) {
            abort_unless(StaffCapability::manages($request->user()), 403);
            $ticket->forceFill(array_intersect_key($data, ['kind' => 1, 'service' => 1]))->save();
        }

        return response()->json(['ticket' => TicketPresenter::staff($this->load($ticket->fresh()), $request->user())]);
    }

    /** Convert to a project (needs one of the agency's active assignments) or mark as a change request. Idempotent. */
    public function convert(Request $request, string $ref, TicketConversionService $conversion): JsonResponse
    {
        $data = $request->validate(['to' => ['required', Rule::in(['project', 'change_request'])], 'assignment_id' => ['required_if:to,project', 'nullable', 'integer'], 'title' => ['nullable', 'string', 'max:160']]);
        $ticket = $this->find($request, $ref);
        $project = null;
        if ($data['to'] === 'project') {
            $project = $conversion->toProject($ticket, $request->user(), $data);
        } else {
            $conversion->toChangeRequest($ticket, $request->user());
        }

        return response()->json(['ticket' => TicketPresenter::staff($this->load($ticket->fresh()), $request->user()), 'project' => $project ? ['id' => $project->id, 'title' => $project->title] : null]);
    }

    /** Propose (builder) or decide (delivery manager) the scope classification and billing status. */
    public function classify(Request $request, string $ref, TicketOperations $ops): JsonResponse
    {
        $data = $request->validate([
            'scope_classification' => ['required', Rule::in(array_keys(config('support.scope_classifications')))],
            'billing_status' => ['nullable', Rule::in(config('support.billing_statuses'))], 'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $ticket = $ops->classify($this->find($request, $ref), $request->user(), $data);

        return response()->json(['ticket' => TicketPresenter::staff($this->load($ticket->fresh()), $request->user())]);
    }

    public function approveScope(Request $request, string $ref, TicketOperations $ops): JsonResponse
    {
        $ticket = $ops->approveProposal($this->find($request, $ref), $request->user());

        return response()->json(['ticket' => TicketPresenter::staff($this->load($ticket->fresh()), $request->user())]);
    }

    public function time(Request $request, string $ref, TicketOperations $ops): JsonResponse
    {
        return response()->json(['time' => $ops->time($this->find($request, $ref))]);
    }

    public function logTime(Request $request, string $ref, TicketOperations $ops): JsonResponse
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'], 'entry_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'activity' => ['nullable', Rule::in(['work', 'qa', 'support'])], 'billable' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:300'],
        ]);
        $ticket = $this->find($request, $ref);
        $ops->logTime($ticket, $request->user(), $data);

        return response()->json(['time' => $ops->time($ticket)], 201);
    }

    /** The agency's active employee assignments, for the convert-to-project dialog. */
    public function assignments(Request $request, string $ref): JsonResponse
    {
        $ticket = $this->find($request, $ref);
        abort_unless(StaffCapability::manages($request->user()), 403);
        $rows = \App\Models\EmployeeAssignment::query()->where('agency_id', $ticket->agency_id)->where('status', 'active')->with('employee:id,name')->get();

        return response()->json(['assignments' => $rows->map(fn ($a): array => ['id' => $a->id, 'employee' => $a->employee?->name])->values()]);
    }

    /** The KPIs of the spec for a date range. Managers, finance and admins. */
    public function dashboard(Request $request, TicketKpis $kpis): JsonResponse
    {
        abort_unless(StaffCapability::dispatches($request->user()) && StaffCapability::has($request->user(), 'triage', 'delivery_manager', 'finance'), 403);
        $f = $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $to = CarbonImmutable::parse($f['to'] ?? now()->toDateString());
        $from = CarbonImmutable::parse($f['from'] ?? $to->subDays(29)->toDateString());

        return response()->json(['kpis' => $kpis->summary($from, $to)]);
    }

    /** Staff for the assignee and reviewer pickers. */
    public function people(Request $request): JsonResponse
    {
        $viewer = $request->user();
        abort_unless(StaffCapability::isStaff($viewer), 403);
        $people = User::query()->whereIn('role', [Role::Admin, Role::Employee])->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role', 'staff_capabilities']);
        // Someone who does not dispatch only needs themselves and the people who can review their work.
        if (! StaffCapability::seesQueue($viewer)) {
            $people = $people->filter(fn (User $u): bool => $u->id === $viewer->id || StaffCapability::has($u, 'qa'))->values();
        }

        return response()->json([
            'people' => $people->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'capabilities' => array_values(array_filter(StaffCapability::ALL, fn (string $c): bool => StaffCapability::has($u, $c)))])->values(),
            // What the status and assign dialogs offer, so the screens never repeat these lists.
            'resolution_categories' => collect(config('support.resolution_categories'))->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values(),
            'teams' => collect(config('support.types'))->pluck('team')->unique()->values(),
            'capabilities' => StaffCapability::ALL,
            'services' => collect(config('support.services'))->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values(),
        ]);
    }

    /** Admin only: which capabilities a person holds. */
    public function setCapabilities(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->role === Role::Admin, 403);
        abort_unless(in_array($user->role, [Role::Employee], true), 422, 'Capabilities apply to employees.');
        $data = $request->validate(['capabilities' => ['present', 'array'], 'capabilities.*' => [Rule::in(StaffCapability::ALL)]]);
        $user->forceFill(['staff_capabilities' => array_values(array_unique($data['capabilities']))])->save();

        return response()->json(['person' => ['id' => $user->id, 'name' => $user->name, 'capabilities' => $user->staff_capabilities]]);
    }

    private function find(Request $request, string $ref): Ticket
    {
        $ticket = Ticket::query()->where('ref', $ref)->with(['agency', 'endClient', 'relatedProject', 'assignee', 'reviewer', 'submitter', 'workItem'])->firstOrFail();
        abort_unless(StaffCapability::isStaff($request->user()) && app(TicketAccess::class)->canView($request->user(), $ticket), 404);

        return $ticket;
    }

    private function load(Ticket $ticket): Ticket
    {
        return $ticket->load(['agency', 'endClient', 'relatedProject', 'assignee', 'reviewer', 'submitter']);
    }
}
