<?php

namespace App\Services\Manager;

use App\Models\Ticket;
use App\Models\TicketLoan;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\TimelineReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The projects a manager may add tickets to, and the room in each: booked hours that no ticket covers yet. The planner
 * fills a project's days in ticket order starting from the first, so what is uncovered is what a new ticket gets next.
 */
class ManagerProjects
{
    public const OPEN = ['scheduled', 'in_progress'];

    /** The manager is the account manager of the project's agency, and that agency is active. */
    public function manages(User $manager, WorkItem $project): bool
    {
        return DB::table('agency_profiles as p')->join('agencies as g', 'g.id', '=', 'p.agency_id')
            ->where('p.agency_id', $project->agency_id)->where('p.account_manager_id', $manager->id)->where('g.status', 'active')
            ->exists();
    }

    /** @return list<array<string, mixed>> */
    public function forEmployee(User $manager, int $employeeId, CarbonImmutable $date): array
    {
        return WorkItem::query()
            ->where('employee_id', $employeeId)
            ->whereIn('status', self::OPEN)
            ->whereIn('agency_id', DB::table('agency_profiles as p')->join('agencies as g', 'g.id', '=', 'p.agency_id')
                ->where('p.account_manager_id', $manager->id)->where('g.status', 'active')->select('p.agency_id'))
            ->whereHas('assignment', fn ($q) => $q->where('status', 'active')->where('employee_id', $employeeId))
            ->with(['agency', 'allocations', 'tickets.allocations', 'tickets.agency', 'tickets.helper'])
            ->orderBy('start_date')->orderBy('id')
            ->get()
            ->map(fn (WorkItem $project): array => $this->payload($project, $date->toDateString()))
            ->values()->all();
    }

    /** @return array<string, mixed> */
    private function payload(WorkItem $project, string $date): array
    {
        $tickets = $project->tickets->sortBy([['position', 'asc'], ['id', 'asc']])->values();
        $counted = $tickets->where('status', '!=', 'cancelled');
        $loans = TicketLoan::query()->whereIn('ticket_id', $tickets->pluck('id'))->whereNull('ended_at')->get()->keyBy('ticket_id');
        $uncovered = $this->uncovered($project, $counted);
        $ticketed = (float) $counted->sum(fn (Ticket $t): float => (float) $t->estimated_hours);

        return [
            'id' => $project->id,
            'title' => $project->title,
            'agency' => ['id' => $project->agency_id, 'name' => $project->agency->name],
            'awaiting_schedule' => $project->isAwaitingSchedule(),
            'hours' => round($project->scheduledHours(), 2),
            // Project hours no ticket has claimed: the most a new ticket can have.
            'room' => round(max(0, $project->scheduledHours() - $ticketed), 2),
            'uncovered_from' => $uncovered->keys()->first(),
            // Hours a new ticket needs so that every booked hour up to the date has one.
            'to_cover' => round($uncovered->filter(fn (int $units, string $day): bool => $day <= $date)->sum() / 100, 2),
            'tickets' => $tickets->map(fn (Ticket $t): array => [
                'lendable' => TicketLoans::blockedReason($t->setRelation('workItem', $project)) === null && $t->status === 'todo',
                'loan' => ($loan = $loans->get($t->id)) === null ? null : ['id' => $loan->id, 'helper' => $t->helper?->name, 'reason' => $loan->reason, 'returnable' => $t->status === 'todo', 'conflicts' => app(TicketLoans::class)->conflicts($loan->setRelation('ticket', $t))],
                'id' => $t->id,
                'key' => $t->key,
                'title' => $t->title,
                'hours' => (float) $t->estimated_hours,
                'status' => $t->status,
                'start_date' => $t->start_date?->toDateString(),
                'due_date' => $t->due_date?->toDateString(),
                'waiting_confirm' => TimelineReview::required() && in_array($t->timeline_status, TimelineReview::PENDING, true),
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, Ticket>  $tickets
     * @return Collection<string, int> hundredths of an hour by date, only dates with something left
     */
    private function uncovered(WorkItem $project, Collection $tickets): Collection
    {
        $given = [];
        foreach ($tickets as $ticket) {
            foreach ($ticket->allocations as $allocation) {
                $day = CarbonImmutable::parse($allocation->work_date)->toDateString();
                $given[$day] = ($given[$day] ?? 0) + (int) round((float) $allocation->hours * 100);
            }
        }
        $left = [];
        foreach ($project->allocations->sortBy('work_date') as $allocation) {
            $day = CarbonImmutable::parse($allocation->work_date)->toDateString();
            $units = (int) round((float) $allocation->hours * 100) - ($given[$day] ?? 0);
            if ($units > 0) {
                $left[$day] = $units;
            }
        }

        return collect($left);
    }
}
