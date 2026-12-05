<?php

namespace App\Services\Manager;

use App\Models\EmployeeAssignment;
use App\Models\TicketEvent;
use App\Models\TicketLoan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How a manager's week went (docs/manager-workspace-plan.md, phase 5): several figures, each with what it was counted
 * from, and deliberately no single score. Hours are of the people the manager has now; tickets and reviews are of the
 * manager's agencies. A week still running is counted up to today.
 */
class ManagerFigures
{
    private const SHORT = ['room', 'no_tickets'];

    public function __construct(private ManagerDay $days) {}

    /** @return array<string, mixed>|null null for a week that has not begun */
    public function week(User $manager, CarbonImmutable $date): ?array
    {
        $monday = $date->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $today = $this->days->today();
        if ($monday->toDateString() > $today->toDateString()) {
            return null;
        }
        $saturday = $monday->addDays(5);
        $last = $saturday->toDateString() > $today->toDateString() ? $today : $saturday;
        $agencies = DB::table('agency_profiles')->where('account_manager_id', $manager->id)->pluck('agency_id')->all();
        $people = $this->people($this->days->team($manager->id), $monday, $last);

        return [
            'from' => $monday->toDateString(),
            'to' => $last->toDateString(),
            'complete' => $last->toDateString() === $saturday->toDateString() && $saturday->toDateString() < $today->toDateString(),
            'hours' => [
                'day' => round((float) $people->sum('day'), 2),
                'booked' => round((float) $people->sum('booked'), 2),
                'given' => round((float) $people->sum('given'), 2),
                'worked' => round((float) $people->sum('worked'), 2),
            ],
            // A person-day counts when the person could work it.
            'short_days' => ['count' => (int) $people->sum('short_days'), 'of' => (int) $people->sum('working_days')],
            'on_time' => $this->onTime($agencies, $monday, $last, $today),
            'overdue' => $this->tickets($agencies)->whereNotIn('t.status', ['done', 'cancelled'])->whereNotIn('w.status', ['completed', 'cancelled'])
                ->whereDate('t.due_date', '<', $today->toDateString())->count(),
            'rework' => $this->rework($agencies, $monday, $saturday),
            'lent' => TicketLoan::query()->whereBetween('created_at', [$monday, $saturday->endOfDay()])
                ->whereHas('ticket', fn ($q) => $q->whereIn('agency_id', $agencies))->count(),
            'balance' => $this->balance($people),
            'people' => $people->values()->all(),
        ];
    }

    /** @param Collection<int, EmployeeAssignment> $team @return Collection<int, array<string, mixed>> */
    private function people(Collection $team, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $figures = $this->days->figures($team->pluck('employee_id')->all(), $from, $to);

        return $team->map(function (EmployeeAssignment $a) use ($figures): array {
            $days = collect($figures[$a->employee_id])->map(fn (array $day, string $date): array => $this->days->sinceJoining($a, $date, $day));
            $working = $days->where('day', '>', 0);

            return [
                'employee' => ['id' => $a->employee_id, 'name' => $a->employee->name],
                'agency' => ['id' => $a->agency_id, 'name' => $a->agency->name],
                'day' => round((float) $days->sum('day'), 2),
                'booked' => round((float) $days->sum('booked'), 2),
                'given' => round((float) $days->sum('given'), 2),
                'worked' => round((float) $days->sum('worked'), 2),
                'working_days' => $working->count(),
                'short_days' => $working->whereIn('state', self::SHORT)->count(),
            ];
        });
    }

    /**
     * Tickets due in the week: finished by their date, out of those finished or already past it.
     *
     * @param  list<int>  $agencies
     * @return array{count: int, of: int}
     */
    private function onTime(array $agencies, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $today): array
    {
        $due = $this->tickets($agencies)->where('t.status', '!=', 'cancelled')
            ->whereDate('t.due_date', '>=', $from->toDateString())->whereDate('t.due_date', '<=', $to->toDateString())
            ->get(['t.id', 't.due_date']);
        $done = TicketEvent::query()->whereIn('ticket_id', $due->pluck('id'))->where('type', 'status_changed')->where('payload->to', 'done')
            ->orderByDesc('id')->get(['ticket_id', 'created_at'])->keyBy('ticket_id');
        $onTime = $of = 0;
        foreach ($due as $ticket) {
            $date = substr((string) $ticket->due_date, 0, 10);
            if ($done->has($ticket->id)) {
                $of++;
                $onTime += $done[$ticket->id]->created_at->setTimezone(config('app.timezone'))->toDateString() <= $date ? 1 : 0;
            } elseif ($date < $today->toDateString()) {
                $of++;
            }
        }

        return ['count' => $onTime, 'of' => $of];
    }

    /** @param list<int> $agencies @return array{count: int, of: int} reviews in the week that sent the work back */
    private function rework(array $agencies, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $decisions = DB::table('ticket_reviews as r')->join('ticket_submissions as s', 's.id', '=', 'r.submission_id')->join('tickets as t', 't.id', '=', 's.ticket_id')
            ->whereIn('t.agency_id', $agencies)->whereBetween('r.created_at', [$from, $to->endOfDay()])->pluck('r.decision');

        return ['count' => $decisions->filter(fn (string $d): bool => $d !== 'approved')->count(), 'of' => $decisions->count()];
    }

    /**
     * The most and least booked person, as a share of the time each could work.
     *
     * @param  Collection<int, array<string, mixed>>  $people
     * @return array<string, array{name: string, percent: int}>|null
     */
    private function balance(Collection $people): ?array
    {
        $shares = $people->where('day', '>', 0)
            ->map(fn (array $p): array => ['name' => $p['employee']['name'], 'percent' => (int) round(100 * $p['booked'] / $p['day'])])
            ->sortBy('percent')->values();

        return $shares->count() < 2 ? null : ['most' => $shares->last(), 'least' => $shares->first()];
    }

    /** @param list<int> $agencies */
    private function tickets(array $agencies): Builder
    {
        return DB::table('tickets as t')->join('work_items as w', 'w.id', '=', 't.work_item_id')->whereIn('w.agency_id', $agencies)->whereNull('t.type');
    }
}
