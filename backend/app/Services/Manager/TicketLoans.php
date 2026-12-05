<?php

namespace App\Services\Manager;

use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\TicketLoan;
use App\Models\User;
use App\Models\WorkItem;
use App\Notifications\TimelineNotice;
use App\Services\TicketEventRecorder;
use App\Services\TicketMover;
use App\Services\TicketNotifier;
use App\Services\TicketPlanner;
use App\Services\TimeTracker;
use App\Services\WorkItemScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A manager passes a ticket nobody has started to a free employee of another of their agencies
 * (docs/manager-workspace-plan.md, section 7). The helper does not join the agency. The ticket's hours move, inside its
 * project, from the project's employee to the helper, so the project still adds up to the same total.
 */
class TicketLoans
{
    /** How far ahead a helper's free time is searched from the chosen day. */
    private const DAYS_AHEAD = 14;

    public function __construct(
        private WorkItemScheduler $scheduler,
        private ManagerDay $managers,
        private ManagerProjects $projects,
        private TicketPlanner $planner,
        private TicketEventRecorder $recorder,
    ) {}

    /** Why this ticket cannot be lent, or null. */
    public static function blockedReason(Ticket $ticket): ?string
    {
        if ($ticket->helper_id !== null) {
            return 'A helper is already working on this ticket.';
        }
        if (($reason = TicketMover::blockedReason($ticket)) !== null) {
            return $reason;
        }

        return $ticket->workItem?->isAwaitingSchedule() ? 'The project has no planned days yet.' : null;
    }

    /**
     * Who in the manager's team could take the ticket, and on which days from the date.
     *
     * @return list<array<string, mixed>>
     */
    public function helpers(User $manager, Ticket $ticket, CarbonImmutable $from): array
    {
        $units = $this->units($ticket->estimated_hours);

        return $this->managers->team($manager->id)
            ->reject(fn (EmployeeAssignment $a): bool => $a->employee_id === $ticket->workItem->employee_id || $a->employee_id === $ticket->helper_id)
            ->map(function (EmployeeAssignment $a) use ($from, $units): array {
                $days = $this->placement($a->employee, $from, $units);

                return [
                    'employee' => ['id' => $a->employee_id, 'name' => $a->employee->name],
                    'agency' => ['id' => $a->agency_id, 'name' => $a->agency->name],
                    'days' => $days === null ? null : $this->hours($days),
                ];
            })
            ->sortBy(fn (array $h): string => $h['days'] === null ? 'z' : $h['days'][0]['date'].$h['days'][count($h['days']) - 1]['date'])
            ->values()->all();
    }

    public function lend(User $manager, Ticket $ticket, int $helperId, CarbonImmutable $from, string $reason): TicketLoan
    {
        $left = null;
        $loan = DB::transaction(function () use ($manager, $ticket, $helperId, $from, $reason, &$left): TicketLoan {
            [$project, $locked] = $this->lock($manager, $ticket);
            // Lending a ticket that is already lent moves it: the first loan ends and the new one starts, or neither.
            if ($locked->helper_id !== null) {
                $left = $this->undo($project, $locked, $helperId, $manager);
            }
            abort_if(($why = self::blockedReason($locked->setRelation('workItem', $project))) !== null, 422, (string) $why);

            $member = $this->managers->team($manager->id)->firstWhere('employee_id', $helperId);
            if ($member === null || $helperId === $project->employee_id) {
                throw ValidationException::withMessages(['helper_id' => 'Choose someone else from your own team.']);
            }
            $helper = User::query()->lockForUpdate()->findOrFail($helperId);
            $units = $this->units($locked->estimated_hours);
            $days = $this->placement($helper, $from, $units);
            if ($days === null) {
                throw ValidationException::withMessages(['helper_id' => "{$helper->name} does not have ".$this->text($units).' free in the two weeks from that day.']);
            }

            $taken = $this->takeFromProject($project, $locked, $units);
            foreach ($days as $date => $given) {
                $this->addRow($project->id, $helper->id, $date, $given, lent: true);
            }
            $loan = TicketLoan::create([
                'ticket_id' => $locked->id, 'helper_id' => $helper->id, 'lent_by' => $manager->id, 'reason' => $reason,
                'hours' => WorkItemScheduler::unitsToHours($units), 'days' => $this->hours($days), 'taken' => $this->hours($taken),
            ]);

            DB::table('ticket_allocations')->where('ticket_id', $locked->id)->delete();
            foreach ($days as $date => $given) {
                DB::table('ticket_allocations')->insert(['ticket_id' => $locked->id, 'work_date' => $date, 'hours' => WorkItemScheduler::unitsToHours($given)]);
            }
            $dates = array_keys($days);
            $locked->forceFill(['helper_id' => $helper->id, 'start_date' => $dates[0], 'due_date' => $dates[count($dates) - 1]])->save();
            $this->replan($project, $locked, $manager, 'ticket_lent');
            $this->recorder->record($locked, 'lent', ['hours' => WorkItemScheduler::unitsToHours($units), 'start' => $dates[0], 'due' => $dates[count($dates) - 1]], $manager);

            return $loan;
        });

        $fresh = $ticket->fresh(['workItem.agency', 'workItem.employee', 'agency']);
        $agency = $fresh->workItem->agency->name;
        $this->tell($loan->helper, $fresh, "Support ticket for {$agency}: {$fresh->title}", "{$manager->name} asked you to help {$agency} with this ticket. Reason: {$reason}", $manager);
        $this->tell($fresh->workItem->employee, $fresh, "A helper takes over: {$fresh->title}", "{$manager->name} passed this ticket to {$loan->helper->name}. Reason: {$reason}", $manager);
        if ($left !== null) {
            $this->tell($left, $fresh, "No longer yours: {$fresh->title}", "{$manager->name} passed this ticket to someone else.", $manager);
        }

        return $loan;
    }

    /**
     * The days from today on which the helper is booked past what they can work, because their own agency booked them
     * or they are away. Empty once the ticket is started: then it is theirs to finish.
     *
     * @return list<string>
     */
    public function conflicts(TicketLoan $loan): array
    {
        if ($loan->ended_at !== null || $loan->ticket->status !== 'todo') {
            return [];
        }
        $today = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $dates = array_values(array_filter(array_column($loan->days, 'date'), fn (string $date): bool => $date >= $today));
        if ($dates === []) {
            return [];
        }
        $from = CarbonImmutable::parse($dates[0], config('app.timezone'));
        $to = CarbonImmutable::parse($dates[count($dates) - 1], config('app.timezone'));
        $booked = collect($this->scheduler->holdingLoans()->dailyAvailability($loan->helper, $from, $to))->pluck('booked_hours', 'date');
        $away = $this->scheduler->awayUnits($loan->helper, $from, $to);

        return array_values(array_filter($dates, fn (string $date): bool => $this->units($booked[$date] ?? 0) + ($away[$date] ?? 0) > WorkItemScheduler::dailyCapacityUnits()));
    }

    /** End the open loan of a ticket that is moving to another helper. Returns the person who had it. */
    private function undo(WorkItem $project, Ticket $ticket, int $newHelperId, User $manager): User
    {
        $loan = TicketLoan::query()->where('ticket_id', $ticket->id)->whereNull('ended_at')->lockForUpdate()->latest('id')->firstOrFail();
        abort_if($ticket->status !== 'todo' || $ticket->timeEntries()->exists(), 422, 'Work has started on this ticket, so it stays with the helper until it is done.');
        if ($loan->helper_id === $newHelperId) {
            throw ValidationException::withMessages(['helper_id' => 'This person already has the ticket. Choose someone else.']);
        }
        $this->removeHelperRows($project->id, $loan);
        // Back onto the days it came from; the new loan takes them again straight away.
        foreach ($loan->taken as $day) {
            $this->addRow($project->id, $project->employee_id, $day['date'], $this->units($day['hours']), lent: false);
        }
        $this->close($loan, $ticket, $manager);

        return $loan->helper;
    }

    /** Give the ticket back to the project's employee, if work has not started and they have room before the due date. */
    public function takeBack(User $manager, TicketLoan $loan): void
    {
        DB::transaction(function () use ($manager, $loan): void {
            [$project, $ticket] = $this->lock($manager, $loan->ticket);
            $open = TicketLoan::query()->lockForUpdate()->findOrFail($loan->id);
            abort_if($open->ended_at !== null || $ticket->helper_id !== $open->helper_id, 422, 'This ticket has already been returned.');
            abort_if($ticket->status !== 'todo' || $ticket->timeEntries()->exists(), 422, 'Work has started on this ticket, so it stays with the helper until it is done.');

            $this->removeHelperRows($project->id, $open);
            $this->giveBack($project, $open);
            $this->close($open, $ticket, $manager);
            $this->replan($project, $ticket, $manager, 'ticket_returned');
            $this->recorder->record($ticket, 'returned', ['hours' => (string) $open->hours], $manager);
        });

        $ticket = $loan->ticket->fresh(['workItem.employee', 'agency']);
        $this->tell($loan->helper, $ticket, "No longer yours: {$ticket->title}", "{$manager->name} took this ticket back.", $manager);
        $this->tell($ticket->workItem->employee, $ticket, "Back with you: {$ticket->title}", "{$manager->name} gave this ticket back to you.", $manager);
    }

    /**
     * End a lending that cannot go on (the ticket is cancelled, or the helper leaves). The hours go back to the project's
     * employee on the same days without asking whether they have room: a day that no longer fits shows to the manager.
     */
    public function release(Ticket $ticket, ?User $actor, bool $replan = false): void
    {
        $loan = TicketLoan::query()->where('ticket_id', $ticket->id)->whereNull('ended_at')->lockForUpdate()->latest('id')->first();
        if ($loan === null) {
            return;
        }
        $project = WorkItem::query()->lockForUpdate()->findOrFail($ticket->work_item_id);
        $this->removeHelperRows($project->id, $loan);
        foreach ($loan->days as $day) {
            $this->addRow($project->id, $project->employee_id, $day['date'], $this->units($day['hours']), lent: false);
        }
        app(TimeTracker::class)->stopForTickets([$ticket->id], 'loan_ended');
        $this->close($loan, $ticket, $actor);
        if ($replan) {
            $this->replan($project, $ticket, $actor, 'ticket_returned');
            $this->recorder->record($ticket, 'returned', ['hours' => (string) $loan->hours], $actor);
        }
    }

    /** @return array{0: WorkItem, 1: Ticket} both locked; the same 404 for another manager's ticket as for none */
    private function lock(User $manager, Ticket $ticket): array
    {
        $project = WorkItem::query()->lockForUpdate()->find($ticket->work_item_id);
        abort_unless($project !== null && $this->projects->manages($manager, $project), 404);
        abort_unless(in_array($project->status, ManagerProjects::OPEN, true), 422, 'Only tickets of open projects can be lent.');
        abort_unless(EmployeeAssignment::query()->whereKey($project->assignment_id)->where('status', 'active')->exists(), 422, 'The project no longer has an active employee.');

        return [$project, Ticket::query()->lockForUpdate()->findOrFail($ticket->id)];
    }

    /**
     * The helper's free time from the date. Today counts even after the booking cut-off: the manager is filling it.
     *
     * @return array<string, int>|null units by date, or null when it does not fit
     */
    private function placement(User $helper, CarbonImmutable $from, int $units): ?array
    {
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $from = $from->max($today);
        $to = $from->addDays(self::DAYS_AHEAD - 1);
        $context = [...$this->scheduler->dateContext(), 'before_cutoff' => true];
        $booked = collect($this->scheduler->holdingLoans()->dailyAvailability($helper, $from, $to))->pluck('booked_hours', 'date');
        $away = $this->scheduler->awayUnits($helper, $from, $to);

        $days = [];
        for ($date = $from; $units > 0 && $date <= $to; $date = $date->addDay()) {
            if ($this->scheduler->skipReason($date, $context) !== null) {
                continue;
            }
            $key = $date->toDateString();
            $free = WorkItemScheduler::dailyCapacityUnits() - ($away[$key] ?? 0) - $this->units($booked[$key] ?? 0);
            if ($free > 0) {
                $days[$key] = min($free, $units);
                $units -= $days[$key];
            }
        }

        return $units === 0 ? $days : null;
    }

    /**
     * Free the project employee: first the days the ticket sat on, then the latest days still ahead, then past ones.
     *
     * @return array<string, int> units taken by date
     */
    private function takeFromProject(WorkItem $project, Ticket $ticket, int $units): array
    {
        $today = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $planned = DB::table('ticket_allocations')->where('ticket_id', $ticket->id)->pluck('work_date')->map(fn ($d): string => substr((string) $d, 0, 10))->all();
        $rows = DB::table('work_item_allocations')->where('work_item_id', $project->id)->where('is_lent', false)->get()
            ->sortByDesc(function (object $row) use ($today, $planned): string {
                $date = substr((string) $row->work_date, 0, 10);

                return ($date < $today ? '0' : (in_array($date, $planned, true) ? '2' : '1')).$date;
            });

        $taken = [];
        foreach ($rows as $row) {
            if ($units === 0) {
                break;
            }
            $has = $this->units($row->hours);
            $take = min($has, $units);
            $has === $take
                ? DB::table('work_item_allocations')->where('id', $row->id)->delete()
                : DB::table('work_item_allocations')->where('id', $row->id)->update(['hours' => WorkItemScheduler::unitsToHours($has - $take)]);
            $taken[substr((string) $row->work_date, 0, 10)] = $take;
            $units -= $take;
        }
        abort_if($units > 0, 422, "The project's planned days do not hold this ticket's hours.");

        return $taken;
    }

    private function giveBack(WorkItem $project, TicketLoan $loan): void
    {
        $employee = User::query()->lockForUpdate()->findOrFail($project->employee_id);
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $left = $this->units($loan->hours);

        // The days it came from, where they are still ahead and still free.
        foreach ($loan->taken as $day) {
            $date = CarbonImmutable::parse($day['date'], config('app.timezone'));
            if ($date < $today || $left === 0) {
                continue;
            }
            $fit = $this->scheduler->holdingLoans()->plan($employee, $date, $date, min($left, $this->units($day['hours'])));
            if ($fit !== null) {
                $this->addRow($project->id, $employee->id, $date->toDateString(), $fit[0]['units'], lent: false);
                $left -= $fit[0]['units'];
            }
        }
        if ($left === 0) {
            return;
        }
        $due = CarbonImmutable::parse($project->due_date->toDateString(), config('app.timezone'));
        $plan = $this->scheduler->holdingLoans()->plan($employee, $today, $due, $left);
        if ($plan === null) {
            throw ValidationException::withMessages(['loan' => "{$employee->name} has no room for these hours before the project is due on ".$due->format('j M').'. Free some of their time first.']);
        }
        foreach ($plan as $row) {
            $this->addRow($project->id, $employee->id, $row['work_date'], $row['units'], lent: false);
        }
    }

    private function removeHelperRows(int $projectId, TicketLoan $loan): void
    {
        foreach ($loan->days as $day) {
            $row = $this->row($projectId, $loan->helper_id, $day['date']);
            if ($row === null) {
                continue;
            }
            $rest = $this->units($row->hours) - $this->units($day['hours']);
            $rest > 0
                ? DB::table('work_item_allocations')->where('id', $row->id)->update(['hours' => WorkItemScheduler::unitsToHours($rest)])
                : DB::table('work_item_allocations')->where('id', $row->id)->delete();
        }
    }

    private function row(int $projectId, int $employeeId, string $date): ?object
    {
        return DB::table('work_item_allocations')->where('work_item_id', $projectId)->where('employee_id', $employeeId)->whereDate('work_date', $date)->first();
    }

    private function addRow(int $projectId, int $employeeId, string $date, int $units, bool $lent): void
    {
        $row = $this->row($projectId, $employeeId, $date);
        if ($row !== null) {
            DB::table('work_item_allocations')->where('id', $row->id)->update(['hours' => WorkItemScheduler::unitsToHours($this->units($row->hours) + $units)]);

            return;
        }
        DB::table('work_item_allocations')->insert([
            'work_item_id' => $projectId, 'employee_id' => $employeeId, 'work_date' => $date,
            'hours' => WorkItemScheduler::unitsToHours($units), 'is_lent' => $lent, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function close(TicketLoan $loan, Ticket $ticket, ?User $actor): void
    {
        $loan->update(['ended_at' => now(), 'ended_by' => $actor?->id]);
        DB::table('ticket_allocations')->where('ticket_id', $ticket->id)->delete();
        $ticket->forceFill(['helper_id' => null, 'start_date' => null, 'due_date' => null])->save();
    }

    private function replan(WorkItem $project, Ticket $ticket, ?User $actor, string $cause): void
    {
        $this->planner->plan($project->fresh(), null, ['type' => $cause, 'ticket_id' => $ticket->id, 'ticket_key' => $ticket->key, 'actor' => $actor, 'unnamed' => true]);
    }

    private function tell(?User $user, Ticket $ticket, string $title, string $body, User $actor): void
    {
        if ($user === null || $user->id === $actor->id) {
            return;
        }
        // A message that cannot be sent never undoes a lending that is already saved.
        rescue(fn () => app(TicketNotifier::class)->send($user, TimelineNotice::class, [
            'project_id' => $ticket->work_item_id, 'title' => $title, 'body' => $body,
            'url_path' => '/my-work/tickets', 'actor_name' => $actor->name, 'action_text' => 'Open my tickets',
        ]));
    }

    private function units(mixed $hours): int
    {
        return (int) round((float) $hours * 100);
    }

    /** @param  array<string, int>  $days @return list<array{date: string, hours: float}> */
    private function hours(array $days): array
    {
        ksort($days);

        return array_map(fn (string $date, int $units): array => ['date' => $date, 'hours' => $units / 100], array_keys($days), array_values($days));
    }

    private function text(int $units): string
    {
        return ($units / 100).' h';
    }
}
