<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Reports\Capacity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Employee questions: only their own schedule, tickets, deadlines and logged time. Read only, rules only, no AI. */
class EmployeeAnswers extends AnswerSet
{
    public function questions(User $user): array
    {
        return [
            ['key' => 'employee_my_week', 'label' => 'What does my week look like?', 'description' => 'Hours scheduled for you each day this week, against your 36 h capacity.', 'category' => 'My work'],
            ['key' => 'employee_open_tickets', 'label' => 'Which tickets are open for me?', 'description' => 'Tickets on your projects that are not done yet.', 'category' => 'My work'],
            ['key' => 'employee_logged_time', 'label' => 'How much time have I logged this week?', 'description' => 'Logged time compared with what was scheduled.', 'category' => 'Time'],
            ['key' => 'employee_today', 'label' => 'What should I work on today?', 'description' => 'Tickets planned for today, and what needs your move first.', 'category' => 'My work'],
            ['key' => 'employee_attention', 'label' => 'What needs my attention?', 'description' => 'Changes requested, blocked and overdue tickets.', 'category' => 'My work'],
            ['key' => 'employee_waiting', 'label' => 'What is waiting on the client?', 'description' => 'Tickets in review or waiting for the client to answer.', 'category' => 'My work'],
            ['key' => 'employee_deadlines', 'label' => 'What is due in the next 7 days?', 'description' => 'Ticket due dates coming up this week.', 'category' => 'My work'],
        ];
    }

    public function answer(string $key, User $user, array $params): ?array
    {
        return match ($key) {
            'employee_my_week' => $this->myWeek($user),
            'employee_open_tickets' => $this->tickets($user),
            'employee_logged_time' => $this->logged($user),
            'employee_today' => $this->todayPlan($user),
            'employee_attention' => $this->attention($user),
            'employee_waiting' => $this->waiting($user),
            'employee_deadlines' => $this->deadlines($user),
            default => null,
        };
    }

    /** @return array<string, float> date => scheduled hours this week */
    private function scheduledByDay(User $user): array
    {
        [$from, $to] = $this->week();

        return DB::table('work_item_allocations as a')
            ->join('work_items as wi', 'wi.id', '=', 'a.work_item_id')
            ->where('a.employee_id', $user->id)
            ->where('wi.status', '<>', 'cancelled')
            ->whereRaw('DATE(a.work_date) >= ? AND DATE(a.work_date) <= ?', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('DATE(a.work_date) AS day, SUM(a.hours) AS hours')
            ->groupByRaw('DATE(a.work_date)')
            ->pluck('hours', 'day')
            ->map(fn ($h): float => (float) $h)
            ->all();
    }

    private function myWeek(User $user): array
    {
        [$from, $to] = $this->week();
        $byDay = $this->scheduledByDay($user);
        $total = array_sum($byDay);
        $rows = [];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            $rows[] = [$day->format('D j M'), $this->hours($byDay[$day->toDateString()] ?? 0)];
        }

        return [
            'title' => 'Your week',
            'blocks' => [
                $this->progress($this->weekLabel(), [$this->progressItem('Scheduled for you', $total, Capacity::hours($from, $to))]),
                $this->table('By day', ['Day', 'Scheduled'], $rows),
            ],
            'empty_message' => $total == 0 ? 'Nothing is scheduled for you this week.' : null,
        ];
    }

    private function tickets(User $user): array
    {
        $rows = DB::table('tickets as t')
            ->join('work_items as wi', 'wi.id', '=', 't.work_item_id')
            ->leftJoin('agencies as ag', 'ag.id', '=', 't.agency_id')
            ->where('wi.employee_id', $user->id)
            ->whereNotIn('t.status', ['done', 'cancelled'])
            ->whereIn('wi.status', \App\Services\Reports\ProjectReport::OPEN)
            ->orderByRaw('CASE WHEN t.due_date IS NULL THEN 1 ELSE 0 END, t.due_date')
            ->limit(15)
            ->get(['t.title', 't.number', 't.status', 't.due_date', 'ag.ticket_prefix', 'wi.title as project']);

        return [
            'title' => 'Your open tickets',
            'blocks' => [$this->listBlock('Earliest due first', $rows->map(function (object $r): array {
                $key = $r->ticket_prefix && $r->number ? "{$r->ticket_prefix}-{$r->number}" : null;

                return [
                    'title' => ($key ? "{$key} · " : '').$r->title,
                    'subtitle' => $r->project.' · '.str_replace('_', ' ', $r->status),
                    'meta' => $r->due_date ? 'Due '.$this->date((string) $r->due_date) : 'No due date',
                    'href' => $key ? "/tickets/{$key}" : null,
                ];
            })->all())],
            'empty_message' => $rows->isEmpty() ? 'You have no open tickets.' : null,
        ];
    }

    private function logged(User $user): array
    {
        [$from, $to] = $this->week();
        $minutes = (int) DB::table('time_entries')
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereNotNull('minutes')
            ->whereRaw('DATE(entry_date) >= ? AND DATE(entry_date) <= ?', [$from->toDateString(), $to->toDateString()])
            ->sum('minutes');
        $logged = round($minutes / 60, 2);
        $scheduled = array_sum($this->scheduledByDay($user));

        return [
            'title' => 'Time logged this week',
            'blocks' => [$this->stats($this->weekLabel(), [
                ['label' => 'Logged', 'value' => $this->hours($logged)],
                ['label' => 'Scheduled', 'value' => $this->hours($scheduled)],
                ['label' => 'Logged vs scheduled', 'value' => $this->percent($scheduled > 0 ? round($logged / $scheduled * 100, 1) : null)],
            ])],
            'empty_message' => $minutes === 0 ? 'You have not logged any time this week. Start a timer from a ticket.' : null,
        ];
    }

    /** The employee's open tickets (not done, not cancelled) on projects that are still open. */
    private function openTickets(User $user): \Illuminate\Database\Query\Builder
    {
        return DB::table('tickets as t')
            ->join('work_items as wi', 'wi.id', '=', 't.work_item_id')
            ->leftJoin('agencies as ag', 'ag.id', '=', 't.agency_id')
            ->where('wi.employee_id', $user->id)
            ->whereNotIn('t.status', ['done', 'cancelled'])
            ->whereIn('wi.status', \App\Services\Reports\ProjectReport::OPEN);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function ticketItems($rows, callable $meta): array
    {
        return $rows->map(function (object $r) use ($meta): array {
            $key = $r->ticket_prefix && $r->number ? "{$r->ticket_prefix}-{$r->number}" : null;

            return [
                'title' => ($key ? "{$key} · " : '').$r->title,
                'subtitle' => $r->project.' · '.str_replace('_', ' ', $r->status),
                'meta' => $meta($r),
                'href' => $key ? "/tickets/{$key}" : null,
            ];
        })->all();
    }

    private const COLUMNS = ['t.title', 't.number', 't.status', 't.due_date', 'ag.ticket_prefix', 'wi.title as project'];

    private function todayPlan(User $user): array
    {
        $today = $this->today()->toDateString();
        $planned = $this->openTickets($user)
            ->join('ticket_allocations as a', 'a.ticket_id', '=', 't.id')
            ->whereRaw('DATE(a.work_date) = ?', [$today])
            ->selectRaw('t.title, t.number, t.status, t.due_date, ag.ticket_prefix, wi.title as project, SUM(a.hours) as planned_hours')
            ->groupBy('t.id', 't.title', 't.number', 't.status', 't.due_date', 'ag.ticket_prefix', 'wi.title')
            ->orderBy('t.due_date')
            ->limit(15)
            ->get();
        $first = $this->openTickets($user)->whereIn('t.status', ['changes_requested', 'blocked'])->orderBy('t.due_date')->limit(5)->get(self::COLUMNS);

        $blocks = [];
        if ($first->isNotEmpty()) {
            $blocks[] = $this->listBlock('Needs your move first', $this->ticketItems($first, fn (object $r): string => $r->status === 'blocked' ? 'You marked it blocked' : 'The client asked for changes'));
        }
        if ($planned->isNotEmpty()) {
            $blocks[] = $this->listBlock('Planned for today · '.$this->hours((float) $planned->sum('planned_hours')), $this->ticketItems($planned, fn (object $r): string => $this->hours((float) $r->planned_hours).' planned'));
        }

        return [
            'title' => 'Your day',
            'blocks' => $blocks,
            'empty_message' => $blocks === [] ? 'Nothing is planned for you today and nothing needs your move.' : null,
        ];
    }

    private function attention(User $user): array
    {
        $today = $this->today()->toDateString();
        $changes = $this->openTickets($user)->whereIn('t.status', ['changes_requested', 'blocked'])->orderBy('t.due_date')->limit(15)->get(self::COLUMNS);
        $late = $this->openTickets($user)->whereNotIn('t.status', ['changes_requested', 'blocked'])->whereNotNull('t.due_date')
            ->whereRaw('DATE(t.due_date) < ?', [$today])->orderBy('t.due_date')->limit(15)->get(self::COLUMNS);

        $blocks = [];
        if ($changes->isNotEmpty()) {
            $blocks[] = $this->listBlock('Your move ('.$changes->count().')', $this->ticketItems($changes, fn (object $r): string => $r->status === 'blocked' ? 'Blocked by you' : 'Changes requested'));
        }
        if ($late->isNotEmpty()) {
            $blocks[] = $this->listBlock('Overdue ('.$late->count().')', $this->ticketItems($late, fn (object $r): string => $this->daysLate((string) $r->due_date).' day(s) late'));
        }

        return ['title' => 'What needs your attention', 'blocks' => $blocks, 'empty_message' => $blocks === [] ? 'Nothing needs your attention right now.' : null];
    }

    private function waiting(User $user): array
    {
        $rows = $this->openTickets($user)->whereIn('t.status', ['waiting_on_client', 'in_review'])->orderBy('t.due_date')->limit(15)->get(self::COLUMNS);

        return [
            'title' => 'Waiting on the client',
            'blocks' => $rows->isEmpty() ? [] : [$this->listBlock('Their move ('.$rows->count().')', $this->ticketItems($rows, fn (object $r): string => $r->status === 'in_review' ? 'In review' : 'Waiting for an answer'))],
            'empty_message' => $rows->isEmpty() ? 'Nothing is waiting on the client.' : null,
        ];
    }

    private function deadlines(User $user): array
    {
        $today = $this->today();
        $rows = $this->openTickets($user)->whereNotNull('t.due_date')
            ->whereRaw('DATE(t.due_date) >= ? AND DATE(t.due_date) <= ?', [$today->toDateString(), $today->addDays(7)->toDateString()])
            ->orderBy('t.due_date')->limit(15)->get(self::COLUMNS);

        return [
            'title' => 'Due in the next 7 days',
            'blocks' => $rows->isEmpty() ? [] : [$this->listBlock('Earliest first', $this->ticketItems($rows, fn (object $r): string => 'Due '.$this->date((string) $r->due_date)))],
            'empty_message' => $rows->isEmpty() ? 'No ticket of yours is due in the next 7 days.' : null,
        ];
    }
}