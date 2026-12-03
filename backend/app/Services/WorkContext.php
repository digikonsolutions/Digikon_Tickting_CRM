<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What an employee was working on, and when: the internal team task their timer ran on; otherwise the ticket they had
 * "in progress" (from its status history), or the project when it is worked without tickets. Browser history is only
 * kept for these periods and is linked to them. A running task timer is the clearest statement of what someone is doing,
 * so it comes before a ticket that was merely left in progress.
 */
class WorkContext
{
    /**
     * What the employee is working on right now, or null.
     *
     * @return array{ticket_id: int|null, ticket_key: string|null, title: string, work_item_id: int|null, project_title: string, team_task_id: int|null}|null
     */
    public function current(User $employee): ?array
    {
        $timer = TimeEntry::query()->where('user_id', $employee->id)->whereNotNull('team_task_id')
            ->where('source', 'timer')->whereNull('ended_at')->with('teamTask.list.space')->latest('id')->first();
        if ($timer?->teamTask !== null) {
            $list = $timer->teamTask->list;

            return ['ticket_id' => null, 'ticket_key' => null, 'title' => $timer->teamTask->title, 'work_item_id' => null, 'project_title' => $list->space->name.': '.$list->name, 'team_task_id' => $timer->team_task_id];
        }

        return $this->ticketOrProject($employee);
    }

    /** The ticket or ticket-less project in progress right now, leaving team tasks aside. @return array<string, mixed>|null */
    public function ticketOrProject(User $employee): ?array
    {
        // A ticket without a project is worked by timing it.
        $timed = TimeEntry::query()->where('user_id', $employee->id)->whereNotNull('ticket_id')->whereNull('work_item_id')
            ->where('source', 'timer')->whereNull('ended_at')->with('ticket')->latest('id')->first();
        if ($timed?->ticket !== null) {
            return ['ticket_id' => $timed->ticket_id, 'ticket_key' => $timed->ticket->ref ?? $timed->ticket->key, 'title' => $timed->ticket->title, 'work_item_id' => null, 'project_title' => 'Ticket without a project', 'team_task_id' => null];
        }

        $ticket = Ticket::query()->with(['agency', 'workItem'])
            ->where('status', 'in_progress')
            ->whereHas('workItem', fn ($query) => $query->where('employee_id', $employee->id)->whereIn('status', ['scheduled', 'in_progress']))
            ->orderByDesc('started_at')->orderByDesc('id')
            ->first();
        if ($ticket !== null) {
            return ['ticket_id' => $ticket->id, 'ticket_key' => $ticket->key, 'title' => $ticket->title, 'work_item_id' => $ticket->work_item_id, 'project_title' => $ticket->workItem->title, 'team_task_id' => null];
        }

        $project = WorkItem::query()->where('employee_id', $employee->id)->where('status', 'in_progress')
            ->whereDoesntHave('tickets', fn ($query) => $query->where('status', '!=', 'cancelled'))
            ->orderByDesc('started_at')->first();

        return $project === null ? null : ['ticket_id' => null, 'ticket_key' => null, 'title' => $project->title, 'work_item_id' => $project->id, 'project_title' => $project->title, 'team_task_id' => null];
    }

    /**
     * Periods of work between two moments: [start, end|null, ticket_id|null, work_item_id|null, team_task_id|null].
     *
     * @return Collection<int, array{start: CarbonImmutable, end: CarbonImmutable|null, ticket_id: int|null, work_item_id: int|null, team_task_id?: int}>
     */
    public function periods(User $employee, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $tickets = Ticket::query()
            ->whereHas('workItem', fn ($query) => $query->where('employee_id', $employee->id))
            ->where(fn ($query) => $query->where('status', 'in_progress')->orWhereNotNull('started_at'))
            ->get(['id', 'work_item_id', 'status', 'started_at']);

        $events = TicketEvent::query()
            ->whereIn('ticket_id', $tickets->pluck('id'))
            ->where('type', 'status_changed')
            ->where('created_at', '<=', $to)
            ->orderBy('created_at')->orderBy('id')
            ->get(['ticket_id', 'payload', 'created_at'])
            ->groupBy('ticket_id');

        $periods = collect();
        foreach ($tickets as $ticket) {
            $start = null;
            $history = $events->get($ticket->id, collect());
            foreach ($history as $event) {
                $at = CarbonImmutable::parse($event->created_at);
                if (($event->payload['to'] ?? null) === 'in_progress') {
                    $start ??= $at;
                } elseif (($event->payload['from'] ?? null) === 'in_progress' && $start !== null) {
                    $periods->push(['start' => $start, 'end' => $at, 'ticket_id' => $ticket->id, 'work_item_id' => $ticket->work_item_id]);
                    $start = null;
                }
            }
            // Still in progress: from the last start (or when work first began, for tickets without a status history).
            if ($ticket->status === 'in_progress') {
                $start ??= $ticket->started_at ? CarbonImmutable::parse($ticket->started_at) : null;
                if ($start !== null) {
                    $periods->push(['start' => $start, 'end' => null, 'ticket_id' => $ticket->id, 'work_item_id' => $ticket->work_item_id]);
                }
            }
        }

        // Projects worked directly, without tickets.
        WorkItem::query()->where('employee_id', $employee->id)->whereNotNull('started_at')
            ->whereDoesntHave('tickets', fn ($query) => $query->where('status', '!=', 'cancelled'))
            ->get(['id', 'status', 'started_at', 'completed_at', 'updated_at'])
            ->each(function (WorkItem $project) use ($periods): void {
                $end = $project->completed_at ?? ($project->status === 'cancelled' ? $project->updated_at : null);
                $periods->push(['start' => CarbonImmutable::parse($project->started_at), 'end' => $end ? CarbonImmutable::parse($end) : null, 'ticket_id' => null, 'work_item_id' => $project->id]);
            });

        // Team task timers. A removed entry still counts: what was recorded while it ran stays with the team.
        TimeEntry::withTrashed()->where('user_id', $employee->id)->whereNotNull('team_task_id')->whereNotNull('started_at')
            ->get(['id', 'team_task_id', 'started_at', 'ended_at', 'deleted_at'])
            ->each(function (TimeEntry $entry) use ($periods): void {
                $end = $entry->ended_at ?? $entry->deleted_at;
                $periods->push(['start' => CarbonImmutable::parse($entry->started_at), 'end' => $end ? CarbonImmutable::parse($end) : null, 'ticket_id' => null, 'work_item_id' => null, 'team_task_id' => $entry->team_task_id]);
            });

        // Timers on tickets without a project, which have no project employee to read a status history for.
        TimeEntry::withTrashed()->where('user_id', $employee->id)->whereNotNull('ticket_id')->whereNull('work_item_id')->whereNotNull('started_at')
            ->get(['id', 'ticket_id', 'started_at', 'ended_at', 'deleted_at'])
            ->each(function (TimeEntry $entry) use ($periods): void {
                $end = $entry->ended_at ?? $entry->deleted_at;
                $periods->push(['start' => CarbonImmutable::parse($entry->started_at), 'end' => $end ? CarbonImmutable::parse($end) : null, 'ticket_id' => $entry->ticket_id, 'work_item_id' => null, 'timed' => true]);
            });

        return $periods
            ->filter(fn (array $period): bool => $period['start']->lessThanOrEqualTo($to) && ($period['end'] === null || $period['end']->greaterThanOrEqualTo($from)))
            ->values();
    }

    /**
     * The work a moment belongs to (a team task timer first, then a timed ticket without a project, then the most recently started ticket), or null outside working time.
     *
     * @param  Collection<int, array{start: CarbonImmutable, end: CarbonImmutable|null, ticket_id: int|null, work_item_id: int}>  $periods
     * @return array{ticket_id: int|null, work_item_id: int|null, team_task_id: int|null}|null
     */
    public function at(Collection $periods, CarbonImmutable $moment): ?array
    {
        $match = $periods
            ->filter(fn (array $period): bool => $period['start']->lessThanOrEqualTo($moment) && ($period['end'] === null || $period['end']->greaterThan($moment)))
            ->sortByDesc(fn (array $period): string => (isset($period['team_task_id']) ? '3' : (isset($period['timed']) ? '2' : ($period['ticket_id'] !== null ? '1' : '0'))).$period['start']->format('Y-m-d H:i:s.u'))
            ->first();

        return $match === null ? null : ['ticket_id' => $match['ticket_id'], 'work_item_id' => $match['work_item_id'], 'team_task_id' => $match['team_task_id'] ?? null];
    }
}
