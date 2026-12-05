<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReorderTicketsRequest;
use App\Http\Requests\StoreTicketRequest;
use App\Models\Ticket;
use App\Models\TicketLoan;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Manager\ManagerProjects;
use App\Services\Manager\TicketLoans;
use App\Services\Support\StaffCapability;
use App\Services\TicketEventRecorder;
use App\Services\TicketPlanner;
use App\Services\TimelineReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * A manager adds and orders tickets in the projects of the agencies they are the account manager of. The tickets are
 * created, planned and reviewed exactly like an agency's own; only who may do it differs
 * (docs/manager-workspace-plan.md, phase 3).
 */
class ManagerTicketController extends TicketController
{
    /** One team member's open projects (or the manager's own), with the room each has for tickets. */
    public function projects(Request $request, ManagerProjects $projects): JsonResponse
    {
        $manager = $this->manager($request);
        $data = $request->validate(['employee' => ['required', 'integer'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $date = isset($data['date']) ? CarbonImmutable::parse($data['date'], config('app.timezone')) : CarbonImmutable::now(config('app.timezone'));

        return response()->json(['projects' => $projects->forEmployee($manager, (int) $data['employee'], $date->startOfDay())]);
    }

    public function add(StoreTicketRequest $request, WorkItem $workItem, TicketPlanner $planner, TicketEventRecorder $recorder): JsonResponse
    {
        $manager = $this->managerOf($request, $workItem);
        // The plain fields only: the work order, brief and drafting extras belong to the agency's own forms.
        $data = Arr::only($request->validated(), ['title', 'description', 'estimated_hours', 'priority', 'service_type', 'project_service_id', 'details']);

        return $this->createTicket($workItem, $manager, $data, null, $planner, $recorder);
    }

    public function order(ReorderTicketsRequest $request, WorkItem $workItem, TicketPlanner $planner, TicketEventRecorder $recorder): JsonResponse
    {
        $manager = $this->managerOf($request, $workItem);
        $rescheduled = $this->applyOrder($workItem, $request->validated('ticket_ids'), $manager, $planner, $recorder);

        return response()->json([
            'rescheduled' => $rescheduled,
            'order' => Ticket::query()->where('work_item_id', $workItem->id)->orderBy('position')->orderBy('id')->pluck('id'),
        ]);
    }

    /** Who could take a ticket, and on which days. */
    public function helpers(Request $request, Ticket $ticket, TicketLoans $loans): JsonResponse
    {
        $manager = $this->managerOf($request, $this->projectOf($ticket));
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['helpers' => $loans->helpers($manager, $ticket, $this->day($data['from'] ?? null))]);
    }

    public function lend(Request $request, Ticket $ticket, TicketLoans $loans): JsonResponse
    {
        $manager = $this->managerOf($request, $this->projectOf($ticket));
        $data = $request->validate([
            'helper_id' => ['required', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $loan = $loans->lend($manager, $ticket, (int) $data['helper_id'], $this->day($data['from'] ?? null), trim($data['reason']));

        return response()->json(['loan' => ['id' => $loan->id, 'helper' => $loan->helper->name, 'days' => $loan->days]], 201);
    }

    public function takeBack(Request $request, TicketLoan $loan, TicketLoans $loans): JsonResponse
    {
        $manager = $this->managerOf($request, $this->projectOf($loan->ticket));
        $loans->takeBack($manager, $loan);

        return response()->json(['message' => 'The ticket is back with its project employee.']);
    }

    /** The manager approves a waiting ticket in one of their agencies, as the admin can. */
    public function approve(Request $request, Ticket $ticket, TimelineReview $review): JsonResponse
    {
        $manager = $this->managerOf($request, $this->projectOf($ticket));
        $review->confirmTicket($ticket, $manager);

        return response()->json(['message' => 'Approved. Work on it can start.']);
    }

    private function projectOf(Ticket $ticket): WorkItem
    {
        abort_if($ticket->workItem === null || $ticket->usesLifecycle(), 404);

        return $ticket->workItem;
    }

    private function day(?string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date ?? 'now', config('app.timezone'))->startOfDay();
    }

    private function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless(StaffCapability::managesAgencies($user), 404);

        return $user;
    }

    /** The same 404 for another manager's project as for one that does not exist. */
    private function managerOf(Request $request, WorkItem $workItem): User
    {
        $manager = $this->manager($request);
        abort_unless(app(ManagerProjects::class)->manages($manager, $workItem), 404);
        // Reopening a completed project books new days, which is not part of managing the tickets of open work.
        abort_unless(in_array($workItem->status, ManagerProjects::OPEN, true), 422, 'Tickets can only be changed on open projects.');

        return $manager;
    }
}
