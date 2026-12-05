<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\TicketLoan;
use App\Models\TimelineEvent;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Attachments\AttachmentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The timeline review state machine.
 *
 *   created -> proposed -> in_review -> confirmed
 *                 ^            |
 *                 |            v
 *                 +---- changes_requested        (an admin asks; the owner replies and it is proposed again)
 *   confirmed -> (an edit to hours, dates or days) -> proposed
 *
 * A project and each of its tickets carry their own timeline_status. Confirming a project also confirms every
 * ticket still waiting in it; a ticket added to an already confirmed project is proposed on its own and never
 * disturbs the confirmed work. Allocations are "provisional" exactly while their parent is not confirmed; they
 * still count as booked, so the employee cannot be double-booked while a review is open.
 */
class TimelineReview
{
    public const PENDING = ['proposed', 'in_review', 'changes_requested'];

    public function __construct(private TimelineNotifier $notifier, private TicketPlanner $planner, private AttachmentService $files, private TicketEventRecorder $recorder) {}

    public static function required(): bool
    {
        return (bool) config('scheduling.require_timeline_review', true);
    }

    /** Whether the employee may start work on this ticket: its project and the ticket itself must be confirmed. */
    public static function allowsWork(WorkItem $project, Ticket $ticket): bool
    {
        return ! self::required() || ($project->timeline_status === 'confirmed' && $ticket->timeline_status === 'confirmed');
    }

    /** @param  array<string, mixed>  $extra  keys: before, after, note, subject ('project'|'ticket'), subject_id */
    public function log(WorkItem $project, string $type, ?User $actor, array $extra = []): TimelineEvent
    {
        return TimelineEvent::create([
            'work_item_id' => $project->id,
            'subject_type' => $extra['subject'] ?? 'project',
            'subject_id' => $extra['subject_id'] ?? $project->id,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'actor_role' => $actor?->role->value,
            'type' => $type,
            'before' => $extra['before'] ?? null,
            'after' => $extra['after'] ?? null,
            'note' => $extra['note'] ?? null,
        ]);
    }

    /** @return list<array{date: string, hours: float}> */
    public function days(WorkItem $project): array
    {
        return $project->ownAllocations()->orderBy('work_date')->get()
            ->map(fn ($a): array => ['date' => CarbonImmutable::parse($a->work_date)->toDateString(), 'hours' => round((float) $a->hours, 2)])->all();
    }

    private function reviewDue(): \Illuminate\Support\Carbon
    {
        return now()->addHours((int) config('scheduling.review_overdue_hours', 24));
    }

    /** A new project: provisional schedule, waiting for a review. Call after the project and its allocations exist. */
    public function propose(WorkItem $project, User $creator): void
    {
        if (! self::required()) {
            return;
        }
        $project->forceFill([
            'timeline_status' => 'proposed', 'timeline_proposed_at' => now(), 'timeline_review_due_at' => $this->reviewDue(),
            'timeline_confirmed_at' => null, 'timeline_confirmed_by' => null,
        ])->save();
        $this->log($project, 'proposed', $creator, ['after' => ['days' => $this->days($project), 'start' => $project->start_date?->toDateString(), 'due' => $project->due_date?->toDateString()]]);
        $this->notifier->proposed($project->fresh(['agency', 'client', 'employee']), $creator);
    }

    /** A new ticket: proposed on its own. The project keeps its status (a confirmed project stays confirmed). */
    public function proposeTicket(Ticket $ticket, WorkItem $project, User $creator): void
    {
        if (! self::required()) {
            return;
        }
        $ticket->forceFill(['timeline_status' => 'proposed', 'timeline_proposed_at' => now(), 'timeline_confirmed_at' => null, 'timeline_confirmed_by' => null])->save();
        if ($project->timeline_status === 'confirmed') {
            $project->forceFill(['timeline_review_due_at' => $this->reviewDue()])->save();
        }
        $this->log($project, 'proposed', $creator, ['subject' => 'ticket', 'subject_id' => $ticket->id, 'after' => ['ticket' => $ticket->title, 'start' => $ticket->start_date?->toDateString(), 'due' => $ticket->due_date?->toDateString()]]);
        $this->notifier->proposed($project->fresh(['agency', 'client', 'employee']), $creator, $ticket->title);
    }

    /** An edit to a confirmed project's hours, dates or employee puts the project back to proposed. */
    public function reopen(WorkItem $project, User $actor, string $why): void
    {
        if (! self::required() || $project->timeline_status !== 'confirmed') {
            return;
        }
        $project->forceFill(['timeline_status' => 'proposed', 'timeline_proposed_at' => now(), 'timeline_review_due_at' => $this->reviewDue(), 'timeline_confirmed_at' => null, 'timeline_confirmed_by' => null])->save();
        $this->log($project, 'reopened', $actor, ['note' => $why, 'after' => ['days' => $this->days($project)]]);
        $this->notifier->proposed($project->fresh(['agency', 'client', 'employee']), $actor);
    }

    private function pendingTickets(WorkItem $project)
    {
        return $project->tickets()->whereIn('timeline_status', self::PENDING)->get();
    }

    public function isPending(WorkItem $project): bool
    {
        return in_array($project->timeline_status, self::PENDING, true) || $project->tickets()->whereIn('timeline_status', self::PENDING)->exists();
    }

    /** The first admin to open a review becomes its project manager; the status moves to in_review. */
    public function startReview(WorkItem $project, User $admin): WorkItem
    {
        abort_unless($admin->role === Role::Admin, 403);

        return DB::transaction(function () use ($project, $admin): WorkItem {
            $locked = WorkItem::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless($this->isPending($locked), 422, 'This timeline is already confirmed.');
            $changed = false;
            if ($locked->project_manager_id === null) {
                $locked->forceFill(['project_manager_id' => $admin->id])->save();
                $changed = true;
            }
            if ($locked->timeline_status === 'proposed') {
                $locked->forceFill(['timeline_status' => 'in_review'])->save();
                $changed = true;
            }
            $locked->tickets()->where('timeline_status', 'proposed')->update(['timeline_status' => 'in_review']);
            if ($changed) {
                $this->log($locked, 'review_started', $admin, ['after' => ['project_manager' => $locked->project_manager_id]]);
            }

            return $locked;
        });
    }

    /** Scheduling belongs to administrators only: employees never plan, change or confirm a timeline. */
    public function canEdit(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    /** Days can be rearranged only while nobody has started on a ticket. */
    public function daysLocked(WorkItem $project): bool
    {
        return $project->tickets()->whereNotIn('status', ['todo', 'cancelled'])->exists();
    }

    /**
     * Save the schedule: the project's days, the hours of its tickets, or both together in one transaction, so the
     * total and the tickets can be changed at once without passing through an invalid state in between.
     *
     * `$days` is the FULL desired list (null leaves the days alone). `$ticketHours` lists only tickets to set.
     * Every rule is checked on the server; errors come back per day (`days.N.hours`, `days.N.date`), `days` for
     * totals and weeks, per ticket (`tickets.N.hours`), `tickets` for the project total, and `note`.
     *
     * @param  list<array{date?: mixed, hours?: mixed}>|null  $days
     * @param  list<array{id: int|string, hours: int|float|string}>  $ticketHours
     */
    public function editSchedule(WorkItem $project, User $actor, ?array $days, ?string $dueDate, ?string $note, array $ticketHours = []): WorkItem
    {
        abort_unless($this->canEdit($actor), 404);

        return DB::transaction(function () use ($project, $actor, $days, $dueDate, $note, $ticketHours): WorkItem {
            $locked = WorkItem::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless(in_array($locked->status, ['scheduled', 'in_progress'], true), 422, 'Only an open project has a timeline to edit.');
            $changes = $this->ticketHourChanges($locked, $ticketHours, $note);

            if ($days === null) {
                if ($changes !== []) {
                    $this->applyTicketHours($actor, $changes, (string) $note);
                    $this->replan($locked, $actor, 'ticket_updated');
                    $this->logTicketHours($locked, $actor, $changes, trim((string) $note));
                }

                return $locked;
            }

            abort_if($this->daysLocked($locked), 422, 'Work has already started on this project, so its days can no longer be rearranged here.');
            $employee = User::query()->findOrFail($locked->employee_id);

            $due = $dueDate ?? $locked->due_date->toDateString();
            $before = ['days' => $this->days($locked), 'start' => $locked->start_date->toDateString(), 'due' => $locked->due_date->toDateString()];
            $rows = $this->validatedDays($locked, $employee, $days, $due);

            // The days draw from the plan's pool for the month; a plan with no hours left refuses them.
            app(PlanHours::class)->guard((int) $locked->agency_id, $locked->id, 'days', function () use ($locked, $employee, $rows): void {
                DB::table('work_item_allocations')->where('work_item_id', $locked->id)->where('is_lent', false)->delete();
                foreach ($rows as $row) {
                    DB::table('work_item_allocations')->insert(['work_item_id' => $locked->id, 'employee_id' => $employee->id, 'work_date' => $row['date'], 'hours' => WorkItemScheduler::unitsToHours($row['units'])]);
                }
            });
            $plannedUnits = array_sum(array_column($rows, 'units')) + (int) round($locked->lentHours() * 100);
            $differs = $plannedUnits !== (int) round((float) $locked->estimated_hours * 100);
            $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;
            // estimated_hours is never touched: the agency's request stays as asked, the plan is stored next to it.
            $locked->forceFill([
                'start_date' => $rows[0]['date'], 'due_date' => $due,
                'planned_hours' => $differs ? WorkItemScheduler::unitsToHours($plannedUnits) : null,
                'planned_note' => $differs ? ($cleanNote ?? $locked->planned_note) : null,
                'awaiting_schedule' => false,
            ])->save();
            if ($changes !== []) {
                $this->applyTicketHours($actor, $changes, (string) $note);
            }
            $this->replan($locked, $actor, 'timeline_edit');

            $after = ['days' => $this->days($locked), 'start' => $rows[0]['date'], 'due' => $due, 'planned_hours' => $plannedUnits / 100, 'requested_hours' => (float) $locked->estimated_hours];
            $wasConfirmed = $locked->timeline_status === 'confirmed';
            if ($wasConfirmed) {
                $locked->forceFill(['timeline_status' => 'proposed', 'timeline_proposed_at' => now(), 'timeline_review_due_at' => $this->reviewDue(), 'timeline_confirmed_at' => null, 'timeline_confirmed_by' => null])->save();
                $this->log($locked, 'reopened', $actor, ['note' => 'Dates were edited after confirmation.', 'before' => $before, 'after' => $after]);
            }
            $this->log($locked, 'edited', $actor, ['before' => $before, 'after' => $after, 'note' => $note]);
            if ($before['due'] !== $due) {
                $this->log($locked, 'due_date_changed', $actor, ['before' => ['due' => $before['due']], 'after' => ['due' => $due], 'note' => $note]);
            }
            if ($changes !== []) {
                $this->logTicketHours($locked, $actor, $changes);
            }

            return $locked;
        });
    }

    /**
     * The requested ticket hours that really differ, each checked: a ticket of this project, still open, not below
     * the time already logged on it. A change needs a reason, which the agency can read.
     *
     * @param  list<array{id: int|string, hours: int|float|string}>  $requested
     * @return list<array{ticket: Ticket, from: float, to: float}>
     */
    private function ticketHourChanges(WorkItem $project, array $requested, ?string $note): array
    {
        if ($requested === []) {
            return [];
        }
        $tickets = $project->tickets()->lockForUpdate()->get()->keyBy('id');
        $errors = [];
        $changes = [];
        foreach ($requested as $i => $row) {
            $ticket = $tickets->get((int) $row['id']);
            if ($ticket === null) {
                $errors["tickets.{$i}.id"] = 'This ticket is not part of this project.';

                continue;
            }
            $from = round((float) $ticket->estimated_hours, 2);
            $to = round((float) $row['hours'], 2);
            if (abs($from - $to) < 0.005) {
                continue;
            }
            if ($ticket->helper_id !== null) {
                $errors["tickets.{$i}.hours"] = 'A helper is working on this ticket. Its manager has to take it back before the hours can change.';

                continue;
            }
            if (in_array($ticket->status, ['done', 'cancelled'], true)) {
                $errors["tickets.{$i}.hours"] = 'This ticket is closed, so its hours cannot change.';

                continue;
            }
            $logged = ((int) $ticket->timeEntries()->whereNotNull('minutes')->sum('minutes')) / 60;
            if ($to + 0.0001 < $logged) {
                $errors["tickets.{$i}.hours"] = 'This ticket already has '.number_format($logged, 2, '.', '').' h logged. The hours cannot go below that.';

                continue;
            }
            $changes[] = ['ticket' => $ticket, 'from' => $from, 'to' => $to];
        }
        $length = mb_strlen(trim((string) $note));
        if ($changes !== [] && ($length < 5 || $length > 500)) {
            $errors['note'] = 'Say why the ticket hours are changing, in 5 to 500 characters. The agency can read it.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $changes;
    }

    /** @param  list<array{ticket: Ticket, from: float, to: float}>  $changes */
    private function applyTicketHours(User $actor, array $changes, string $reason): void
    {
        foreach ($changes as $change) {
            $change['ticket']->update(['estimated_hours' => WorkItemScheduler::unitsToHours((int) round($change['to'] * 100))]);
            $this->recorder->record($change['ticket'], 'hours_adjusted', [
                'from' => number_format($change['from'], 2, '.', ''), 'to' => number_format($change['to'], 2, '.', ''), 'reason' => trim($reason),
            ], $actor);
        }
    }

    /** @param  list<array{ticket: Ticket, from: float, to: float}>  $changes */
    private function logTicketHours(WorkItem $project, User $actor, array $changes, ?string $note = null): void
    {
        $this->log($project, 'ticket_hours', $actor, ['note' => $note, 'after' => ['tickets' => array_map(fn (array $c): array => [
            'key' => $c['ticket']->key, 'title' => $c['ticket']->title, 'from' => $c['from'], 'to' => $c['to'],
        ], $changes)]]);
    }

    /** The tickets have to fit in the project's total; then their dates are laid out over the project's days again. */
    private function replan(WorkItem $project, User $actor, string $cause): void
    {
        $open = $project->tickets()->where('status', '!=', 'cancelled')->whereNull('helper_id')->get(['id', 'status', 'estimated_hours']);
        $inTickets = (int) $open->sum(fn (Ticket $t): int => (int) round((float) $t->estimated_hours * 100));
        $total = (int) round($project->ownHours() * 100);
        if ($open->where('status', '!=', 'done')->isNotEmpty() && $inTickets > $total) {
            throw ValidationException::withMessages(['tickets' => $total === 0
                ? 'Plan the project days first, then give hours to the tickets.'
                : 'The tickets add up to '.WorkItemScheduler::unitsToHours($inTickets).' h but the project has '.WorkItemScheduler::unitsToHours($total).' h. Lower the ticket hours or plan more days.']);
        }
        try {
            $this->planner->plan($project, null, ['type' => $cause, 'actor' => $actor, 'actor_name' => $actor->name]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['tickets' => $e->errors()['estimated_hours'][0] ?? 'The ticket hours do not fit the planned days.']);
        }
    }

    /**
     * @param  list<array{date?: mixed, hours?: mixed}>  $days
     * @return list<array{date: string, units: int}>
     */
    private function validatedDays(WorkItem $project, User $employee, array $days, string $due): array
    {
        $errors = [];
        $today = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $cap = WorkItemScheduler::dailyCapacityUnits();
        $weekCap = (int) round((float) config('scheduling.weekly_capacity_hours', 36) * 100);
        $others = $this->othersBooked($project, $employee);
        $current = [];
        foreach ($this->days($project) as $day) {
            $current[$day['date']] = (int) round($day['hours'] * 100);
        }
        $given = array_values(array_filter(array_map(fn (array $day): string => (string) ($day['date'] ?? ''), $days), fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1));
        $away = $given === [] ? [] : app(TimeAway::class)->units($employee->id, CarbonImmutable::parse(min($given)), CarbonImmutable::parse(max($given)));
        $changedWeeks = [];
        $rows = [];
        $seen = [];

        if ($days === []) {
            throw ValidationException::withMessages(['days' => 'Add at least one day.']);
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            throw ValidationException::withMessages(['due_date' => 'Enter a valid due date.']);
        }

        foreach ($days as $i => $day) {
            $date = (string) ($day['date'] ?? '');
            $hours = $day['hours'] ?? null;
            try {
                $parsed = CarbonImmutable::createFromFormat('Y-m-d', $date, config('app.timezone'));
                if ($parsed === false || $parsed->toDateString() !== $date) {
                    throw new \InvalidArgumentException;
                }
            } catch (\Throwable) {
                $errors["days.{$i}.date"] = 'Enter a valid date.';

                continue;
            }
            if (isset($seen[$date])) {
                $errors["days.{$i}.date"] = 'This date is listed twice.';

                continue;
            }
            $seen[$date] = true;
            if (! is_numeric($hours) || (float) $hours <= 0) {
                $errors["days.{$i}.hours"] = 'Enter the hours for this day (more than 0).';

                continue;
            }
            $units = (int) round((float) $hours * 100);
            if (abs((float) $hours * 100 - $units) > 0.001) {
                $errors["days.{$i}.hours"] = 'Use at most two decimals.';

                continue;
            }
            // A past day is locked: sent back exactly as it is stored, it is kept without further checks.
            if ($date < $today && ($current[$date] ?? null) === $units) {
                $rows[] = ['date' => $date, 'units' => $units, 'index' => $i];

                continue;
            }
            $changedWeeks[$parsed->startOfWeek(CarbonImmutable::MONDAY)->toDateString()] = true;
            if (! in_array($parsed->dayOfWeekIso, config('scheduling.working_days', [1, 2, 3, 4, 5, 6]), true)) {
                $errors["days.{$i}.date"] = $parsed->dayOfWeek === CarbonImmutable::SUNDAY ? 'Sundays cannot hold work.' : 'This is not a working day.';

                continue;
            }
            if (in_array($date, config('scheduling.non_working_dates', []), true)) {
                $errors["days.{$i}.date"] = 'This date is a non-working day.';

                continue;
            }
            if ($date < $today) {
                $errors["days.{$i}.date"] = 'This date is in the past.';

                continue;
            }
            if ($date > $due) {
                $errors["days.{$i}.date"] = 'This day is after the due date. Move it earlier or propose a later due date.';

                continue;
            }
            $free = max(0, $cap - ($others[$date] ?? 0));
            // A day saved before the leave was approved may be sent back unchanged; nothing new goes onto it.
            $left = max(0, $free - ($away[$date] ?? 0));
            if ($units <= $free && $units > $left && ($current[$date] ?? null) !== $units) {
                $errors["days.{$i}.hours"] = $left === 0
                    ? "{$employee->name} is not available on this day (leave or holiday)."
                    : 'Only '.WorkItemScheduler::unitsToHours($left)." h are free for {$employee->name} on this day (part of it is leave).";

                continue;
            }
            if ($units > $cap) {
                $errors["days.{$i}.hours"] = 'At most '.WorkItemScheduler::unitsToHours($cap).' h can be planned in one day.';

                continue;
            }
            if ($units > $free) {
                $errors["days.{$i}.hours"] = 'Only '.WorkItemScheduler::unitsToHours($free)." h are free for {$employee->name} on this day (other bookings use the rest).";

                continue;
            }
            $rows[] = ['date' => $date, 'units' => $units, 'index' => $i];
        }

        // Weekly limit: this project's hours plus the employee's other bookings in each ISO week.
        $byWeek = [];
        foreach ($rows as $row) {
            $monday = CarbonImmutable::parse($row['date'])->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $byWeek[$monday] = ($byWeek[$monday] ?? 0) + $row['units'];
        }
        foreach ($byWeek as $monday => $units) {
            if (! isset($changedWeeks[$monday])) {
                continue;
            }
            $monDate = CarbonImmutable::parse($monday);
            $otherWeek = 0;
            for ($d = 0; $d < 7; $d++) {
                $otherWeek += $others[$monDate->addDays($d)->toDateString()] ?? 0;
            }
            if ($units + $otherWeek > $weekCap) {
                $errors['days'] = 'The week of '.$monDate->format('D j M').' would have '.WorkItemScheduler::unitsToHours($units + $otherWeek).' h for '.$employee->name.' (the limit is '.WorkItemScheduler::unitsToHours($weekCap).' h per week).';
            }
        }

        // The requested hours are an estimate: the days may add up to more or less. Only per-day, per-week and availability limits apply.
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        usort($rows, fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return array_map(fn (array $r): array => ['date' => $r['date'], 'units' => $r['units']], $rows);
    }

    /** @return array<string, int> hundredths of an hour booked on the employee by every OTHER open project, per date */
    public function othersBooked(WorkItem $project, User $employee): array
    {
        $booked = DB::table('work_item_allocations')->join('work_items', 'work_items.id', '=', 'work_item_allocations.work_item_id')
            ->where('work_item_allocations.employee_id', $employee->id)->where('work_items.id', '<>', $project->id)
            ->whereNotIn('work_items.status', ['completed', 'cancelled'])
            ->selectRaw('DATE(work_item_allocations.work_date) AS d, SUM(work_item_allocations.hours) AS h')->groupByRaw('DATE(work_item_allocations.work_date)')
            ->pluck('h', 'd')->map(fn ($h): int => (int) round((float) $h * 100))->all();
        // A lent ticket nobody has started gives way to the person's own projects.
        foreach (TicketLoan::yieldingUnits($employee->id, '0000-00-00', '9999-12-31') as $date => $units) {
            if (isset($booked[$date])) {
                $booked[$date] = max(0, $booked[$date] - $units);
            }
        }

        return $booked;
    }

    /** An admin confirms; everything still waiting in the project is confirmed with it. */
    public function confirm(WorkItem $project, User $actor): WorkItem
    {
        abort_unless($this->canEdit($actor), 404);

        $locked = DB::transaction(function () use ($project, $actor): WorkItem {
            $locked = WorkItem::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless(in_array($locked->status, ['scheduled', 'in_progress'], true), 422, 'Only an open project can be confirmed.');
            abort_unless($this->isPending($locked), 422, 'There is nothing waiting for confirmation.');
            $projectPending = in_array($locked->timeline_status, self::PENDING, true);
            if ($projectPending) {
                $locked->forceFill(['timeline_status' => 'confirmed', 'timeline_confirmed_at' => now(), 'timeline_confirmed_by' => $actor->id, 'timeline_review_due_at' => null])->save();
            }
            if ($locked->project_manager_id === null) {
                $locked->forceFill(['project_manager_id' => $actor->id])->save();
            }
            foreach ($this->pendingTickets($locked) as $ticket) {
                $ticket->forceFill(['timeline_status' => 'confirmed', 'timeline_confirmed_at' => now(), 'timeline_confirmed_by' => $actor->id])->save();
                $this->log($locked, 'confirmed', $actor, ['subject' => 'ticket', 'subject_id' => $ticket->id, 'after' => ['ticket' => $ticket->title, 'start' => $ticket->start_date?->toDateString(), 'due' => $ticket->due_date?->toDateString()]]);
            }
            if ($projectPending) {
                $this->log($locked, 'confirmed', $actor, ['after' => ['days' => $this->days($locked), 'start' => $locked->start_date->toDateString(), 'due' => $locked->due_date->toDateString()]]);
            }

            return $locked;
        });
        $this->notifier->confirmed($locked->fresh(['agency', 'client', 'employee']), $actor);

        return $locked;
    }

    /**
     * One waiting ticket approved by the manager of its agency (the admin approves through confirm()). The project's own
     * days stay the admin's to confirm, so a ticket in a project still waiting is refused.
     */
    public function confirmTicket(Ticket $ticket, User $manager): Ticket
    {
        return DB::transaction(function () use ($ticket, $manager): Ticket {
            $project = WorkItem::query()->lockForUpdate()->findOrFail($ticket->work_item_id);
            $locked = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            abort_unless(in_array($locked->timeline_status, self::PENDING, true), 422, 'This ticket is not waiting for approval.');
            abort_if(in_array($project->timeline_status, self::PENDING, true), 422, 'The admin confirms this project\u{2019}s days first; its tickets are approved with it.');
            $locked->forceFill(['timeline_status' => 'confirmed', 'timeline_confirmed_at' => now(), 'timeline_confirmed_by' => $manager->id])->save();
            if (! $this->isPending($project)) {
                $project->forceFill(['timeline_review_due_at' => null])->save();
            }
            $this->log($project, 'confirmed', $manager, ['subject' => 'ticket', 'subject_id' => $locked->id, 'after' => ['ticket' => $locked->title, 'start' => $locked->start_date?->toDateString(), 'due' => $locked->due_date?->toDateString()]]);

            return $locked;
        });
    }

    public function requestChanges(WorkItem $project, User $admin, string $message): WorkItem
    {
        abort_unless($admin->role === Role::Admin, 403);

        $locked = DB::transaction(function () use ($project, $admin, $message): WorkItem {
            $locked = WorkItem::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless($this->isPending($locked), 422, 'There is nothing waiting for review.');
            if ($locked->project_manager_id === null) {
                $locked->forceFill(['project_manager_id' => $admin->id])->save();
            }
            if (in_array($locked->timeline_status, self::PENDING, true)) {
                $locked->forceFill(['timeline_status' => 'changes_requested'])->save();
            }
            $locked->tickets()->whereIn('timeline_status', ['proposed', 'in_review'])->update(['timeline_status' => 'changes_requested']);
            $this->log($locked, 'changes_requested', $admin, ['note' => $message]);

            return $locked;
        });
        $this->notifier->changesRequested($locked->fresh(['agency', 'client', 'employee']), $admin, $message);

        return $locked;
    }

    /** The owner (or the client who created it) answers a change request; it goes back to proposed. */
    public function respond(WorkItem $project, User $user, ?string $note, array $files = []): WorkItem
    {
        abort_unless(in_array($user->role, [Role::AgencyOwner, Role::AgencyClient], true) && $user->agency_id === $project->agency_id, 404);
        abort_if($user->role === Role::AgencyClient && $project->client_id !== $user->id, 404);

        $locked = DB::transaction(function () use ($project, $user, $note, $files): WorkItem {
            $locked = WorkItem::query()->lockForUpdate()->findOrFail($project->id);
            $ticketsWaiting = $locked->tickets()->where('timeline_status', 'changes_requested')->exists();
            abort_unless($locked->timeline_status === 'changes_requested' || $ticketsWaiting, 422, 'No changes are waiting for your reply.');
            if ($locked->timeline_status === 'changes_requested') {
                $locked->forceFill(['timeline_status' => 'proposed', 'timeline_proposed_at' => now(), 'timeline_review_due_at' => $this->reviewDue()])->save();
            }
            $locked->tickets()->where('timeline_status', 'changes_requested')->update(['timeline_status' => 'proposed', 'timeline_proposed_at' => now()]);
            foreach ($files as $file) {
                if ($file instanceof UploadedFile) {
                    $this->files->storeForProject($locked, $user, $file);
                }
            }
            $this->log($locked, 'proposed', $user, ['note' => $note, 'after' => ['response' => true, 'files' => count($files)]]);

            return $locked;
        });
        $this->notifier->ownerResponded($locked->fresh(['agency', 'client', 'employee']), $user, $note);

        return $locked;
    }
}
