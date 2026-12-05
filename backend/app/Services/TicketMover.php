<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\DB;

/**
 * "Assign a ticket to an employee" = move it to that employee's project. A project is the unit of assignment: its employee,
 * hours and schedule belong to it, so the ticket is planned in the target project (whose hours must have room) and the
 * project it left is re-planned. Both plans run in one transaction, so a refusal changes nothing.
 */
class TicketMover
{
    public function __construct(private TicketPlanner $planner, private TicketEventRecorder $recorder, private TimelineReview $review) {}

    /** Why this ticket cannot be moved at all, or null. */
    public static function blockedReason(Ticket $ticket): ?string
    {
        if ($ticket->usesLifecycle()) {
            return 'This ticket is handled in the support area.';
        }
        if ($ticket->helper_id !== null) {
            return 'Another person is helping with this ticket.';
        }
        if ($ticket->status !== 'todo') {
            return 'Only tickets that have not started can be given to another employee.';
        }
        if ($ticket->timeEntries()->exists()) {
            return 'Time has already been logged on this ticket.';
        }

        return null;
    }

    public function move(Ticket $ticket, WorkItem $target, User $actor): Ticket
    {
        $moved = DB::transaction(function () use ($ticket, $target, $actor): Ticket {
            $sourceId = $ticket->work_item_id;
            // Lock both projects in id order so two moves in opposite directions cannot deadlock.
            $locked = WorkItem::query()->whereIn('id', [$sourceId, $target->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $locked[$sourceId];
            $dest = $locked[$target->id];
            $lockedTicket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            abort_unless($lockedTicket->work_item_id === $sourceId, 409, 'The ticket was moved meanwhile. Reload and try again.');
            abort_if(self::blockedReason($lockedTicket) !== null, 422, self::blockedReason($lockedTicket));

            $from = ['project_id' => $source->id, 'project' => $source->title, 'employee' => $source->employee?->name];
            $position = ((int) $dest->tickets()->max('position')) + 1;
            DB::table('ticket_allocations')->where('ticket_id', $lockedTicket->id)->delete();
            $lockedTicket->forceFill([
                'work_item_id' => $dest->id,
                'position' => $position,
                'start_date' => null,
                'due_date' => null,
                // A service belongs to its project; the new project may not offer it.
                'project_service_id' => null,
            ])->save();

            $cause = ['type' => 'ticket_moved', 'ticket_id' => $lockedTicket->id, 'ticket_key' => $lockedTicket->key, 'actor' => $actor, 'actor_name' => $actor->name];
            $this->planner->plan($dest, $lockedTicket->id, $cause);
            $this->planner->plan($source, null, $cause);
            $this->recorder->record($lockedTicket, 'assigned', ['from' => $from, 'to' => ['project_id' => $dest->id, 'project' => $dest->title, 'employee' => $dest->employee?->name]], $actor);

            return $lockedTicket;
        });

        // As with any new ticket on a project, the schedule of the moved ticket is proposed for review.
        $fresh = $moved->fresh();
        $this->review->proposeTicket($fresh, $target->fresh(), $actor);

        return $fresh;
    }
}
