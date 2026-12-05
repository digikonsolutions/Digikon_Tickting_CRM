<?php

namespace App\Services\Performance;

use App\Models\AttendanceRecord;
use App\Models\EmployeeFeedback;
use App\Models\LeaveRequest;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An employee's scorecard for one month, computed by plain rules from data already kept: no AI and nothing sent anywhere.
 * Each part has its own 0 to 100 figure, how many data points it rests on, and a plain line saying what was counted. A part
 * with too little data is not scored, and a score needs enough parts: otherwise it says "not enough data" rather than a
 * number. Approved leave is never counted against anyone, and a new joiner's first days are not scored.
 */
class Scorecard
{
    public const LABELS = [
        'reliability' => 'Reliability', 'delivery' => 'On-time delivery', 'quality' => 'Approved at review',
        'estimating' => 'Estimating', 'activity' => 'Hours worked', 'client' => 'Agency ratings',
    ];

    /**
     * @return array{period: string, score: int|null, confidence: string, points: int, parts: list<array{key: string, label: string, score: int|null, points: int, detail: string}>, note: string|null}
     */
    public function compute(User $employee, string $period, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $month = CarbonImmutable::createFromFormat('!Y-m', $period, config('app.timezone'));
        $start = $month->startOfMonth();
        $end = $month->endOfMonth()->startOfDay();
        // A new joiner's first days are not scored.
        $from = $start->max(CarbonImmutable::parse($employee->created_at, config('app.timezone'))->addDays((int) config('performance.new_joiner_days'))->startOfDay());
        if ($from->gt($end)) {
            return ['period' => $period, 'score' => null, 'confidence' => 'none', 'points' => 0, 'parts' => $this->unscored('A new joiner: the first weeks are not scored.'), 'note' => 'This person joined recently, so this month is not scored.'];
        }
        $leave = $this->leaveDates($employee, $from, $end);

        $parts = [
            ...$this->attendanceParts($employee, $from, $end, $leave),
            $this->delivery($employee, $from, $end, $today),
            $this->quality($employee, $from, $end),
            $this->estimating($employee, $from, $end),
            $this->client($employee, $end),
        ];
        $order = array_keys(config('performance.weights'));
        usort($parts, fn (array $a, array $b): int => array_search($a['key'], $order, true) <=> array_search($b['key'], $order, true));

        return $this->overall($period, $parts);
    }

    /** @param  list<array{key: string, label: string, score: int|null, points: int, detail: string}>  $parts */
    private function overall(string $period, array $parts): array
    {
        $weights = config('performance.weights');
        $scored = array_values(array_filter($parts, fn (array $p): bool => $p['score'] !== null));
        $points = (int) array_sum(array_column($scored, 'points'));
        if (count($scored) < (int) config('performance.min_parts')) {
            return ['period' => $period, 'score' => null, 'confidence' => 'none', 'points' => $points, 'parts' => $parts, 'note' => 'Not enough data to give a score this month.'];
        }
        $weight = array_sum(array_map(fn (array $p): int => (int) ($weights[$p['key']] ?? 0), $scored));
        $score = $weight > 0 ? (int) round(array_sum(array_map(fn (array $p): float => $p['score'] * ($weights[$p['key']] ?? 0), $scored)) / $weight) : null;
        $level = config('performance.confidence');
        $confidence = match (true) {
            count($scored) >= $level['high']['parts'] && $points >= $level['high']['points'] => 'high',
            count($scored) >= $level['medium']['parts'] && $points >= $level['medium']['points'] => 'medium',
            default => 'low',
        };

        return ['period' => $period, 'score' => $score, 'confidence' => $confidence, 'points' => $points, 'parts' => $parts, 'note' => null];
    }

    /** @return list<array{key: string, label: string, score: int|null, points: int, detail: string}> */
    private function unscored(string $detail): array
    {
        return array_map(fn (string $key): array => ['key' => $key, 'label' => self::LABELS[$key], 'score' => null, 'points' => 0, 'detail' => $detail], array_keys(self::LABELS));
    }

    /** @return array<string, true> dates (Y-m-d) covered by approved leave */
    private function leaveDates(User $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [];
        foreach (LeaveRequest::query()->where('user_id', $employee->id)->where('status', 'approved')->whereDate('end_date', '>=', $from->toDateString())->whereDate('start_date', '<=', $to->toDateString())->get() as $leave) {
            for ($d = CarbonImmutable::parse($leave->start_date); $d->lte(CarbonImmutable::parse($leave->end_date)); $d = $d->addDay()) {
                $dates[$d->toDateString()] = true;
            }
        }

        return $dates;
    }

    /** Reliability and hours worked, from attendance. @param  array<string, true>  $leave @return list<array{key: string, label: string, score: int|null, points: int, detail: string}> */
    private function attendanceParts(User $employee, CarbonImmutable $from, CarbonImmutable $to, array $leave): array
    {
        $records = AttendanceRecord::query()->where('user_id', $employee->id)->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])->get()
            ->reject(fn (AttendanceRecord $r): bool => isset($leave[CarbonImmutable::parse($r->work_date)->toDateString()]));
        $attended = $records->whereIn('status', ['present', 'late', 'half_day', 'incomplete']);
        $absent = $records->where('status', 'absent')->count();
        $late = $attended->where('is_late', true)->count();
        $days = $attended->count() + $absent;

        $reliability = ['key' => 'reliability', 'label' => self::LABELS['reliability'], 'points' => $days, 'score' => null, 'detail' => "{$attended->count()} days attended, {$late} late, {$absent} absent."];
        if ($days >= (int) config('performance.min_points.reliability')) {
            $reliability['score'] = max(0, min(100, (int) round(100 * ($attended->count() - 0.5 * $late) / $days)));
        }

        $withExpected = $attended->where('expected_minutes', '>', 0);
        $worked = (int) $withExpected->sum('worked_minutes');
        $expected = (int) $withExpected->sum('expected_minutes');
        $activity = ['key' => 'activity', 'label' => self::LABELS['activity'], 'points' => $withExpected->count(), 'score' => null, 'detail' => sprintf('%.1f of %.1f expected hours worked.', $worked / 60, $expected / 60)];
        if ($withExpected->count() >= (int) config('performance.min_points.activity') && $expected > 0) {
            $activity['score'] = min(100, (int) round(100 * $worked / $expected));
        }

        return [$reliability, $activity];
    }

    /** @return array{key: string, label: string, score: int|null, points: int, detail: string} */
    private function delivery(User $employee, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $today): array
    {
        $tickets = Ticket::query()->join('work_items as w', 'w.id', '=', 'tickets.work_item_id')->whereRaw('COALESCE(tickets.helper_id, w.employee_id) = ?', [$employee->id])->whereNull('tickets.type')
            ->whereNotNull('tickets.due_date')->whereBetween('tickets.due_date', [$from->toDateString(), $to->toDateString()])->where('tickets.status', '!=', 'cancelled')
            ->get(['tickets.id', 'tickets.due_date', 'tickets.status']);
        $doneAt = $this->doneAt($tickets->pluck('id')->all());
        $onTime = $total = 0;
        foreach ($tickets as $ticket) {
            $due = CarbonImmutable::parse($ticket->due_date)->toDateString();
            $done = $doneAt[$ticket->id] ?? null;
            if ($done !== null) {
                $total++;
                $onTime += $done->toDateString() <= $due ? 1 : 0;
            } elseif ($due < $today->toDateString()) {
                // Not finished and already past its date: counted as late. One still before its date is not counted yet.
                $total++;
            }
        }
        $part = ['key' => 'delivery', 'label' => self::LABELS['delivery'], 'points' => $total, 'score' => null, 'detail' => "{$onTime} of {$total} tickets due this month were finished by their date."];
        if ($total >= (int) config('performance.min_points.delivery')) {
            $part['score'] = (int) round(100 * $onTime / $total);
        }

        return $part;
    }

    /** @return array{key: string, label: string, score: int|null, points: int, detail: string} */
    private function quality(User $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $reviews = DB::table('ticket_reviews as r')->join('ticket_submissions as s', 's.id', '=', 'r.submission_id')->join('tickets as t', 't.id', '=', 's.ticket_id')
            ->join('work_items as w', 'w.id', '=', 't.work_item_id')->whereRaw('COALESCE(t.helper_id, w.employee_id) = ?', [$employee->id])
            ->whereBetween('r.created_at', [$from->startOfDay(), $to->endOfDay()])->pluck('r.decision');
        $approved = $reviews->where(fn ($d) => $d === 'approved')->count();
        $part = ['key' => 'quality', 'label' => self::LABELS['quality'], 'points' => $reviews->count(), 'score' => null, 'detail' => "{$approved} of {$reviews->count()} reviews approved the work."];
        if ($reviews->count() >= (int) config('performance.min_points.quality')) {
            $part['score'] = (int) round(100 * $approved / $reviews->count());
        }

        return $part;
    }

    /** @return array{key: string, label: string, score: int|null, points: int, detail: string} */
    private function estimating(User $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tickets = Ticket::query()->join('work_items as w', 'w.id', '=', 'tickets.work_item_id')->whereRaw('COALESCE(tickets.helper_id, w.employee_id) = ?', [$employee->id])->whereNull('tickets.type')
            ->where('tickets.status', 'done')->where('tickets.estimated_hours', '>', 0)->get(['tickets.id', 'tickets.estimated_hours']);
        $doneAt = $this->doneAt($tickets->pluck('id')->all());
        $logged = DB::table('time_entries')->whereIn('ticket_id', $tickets->pluck('id'))->whereNull('deleted_at')->whereNotNull('minutes')->selectRaw('ticket_id, SUM(minutes) AS m')->groupBy('ticket_id')->pluck('m', 'ticket_id');
        $errors = [];
        foreach ($tickets as $ticket) {
            $done = $doneAt[$ticket->id] ?? null;
            $minutes = (int) ($logged[$ticket->id] ?? 0);
            if ($done === null || $done->lt($from->startOfDay()) || $done->gt($to->endOfDay()) || $minutes <= 0) {
                continue;
            }
            $errors[] = abs($minutes / 60 - (float) $ticket->estimated_hours) / (float) $ticket->estimated_hours;
        }
        $part = ['key' => 'estimating', 'label' => self::LABELS['estimating'], 'points' => count($errors), 'score' => null, 'detail' => count($errors).' finished tickets had both an estimate and time logged.'];
        if (count($errors) >= (int) config('performance.min_points.estimating')) {
            $mean = array_sum($errors) / count($errors);
            $part['score'] = max(0, (int) round(100 - $mean * 100));
            $part['detail'] .= sprintf(' Hours logged were on average %d%% away from the estimate.', round($mean * 100));
        }

        return $part;
    }

    /** @return array{key: string, label: string, score: int|null, points: int, detail: string} */
    private function client(User $employee, CarbonImmutable $to): array
    {
        $ratings = EmployeeFeedback::query()->where('employee_id', $employee->id)->where('source', 'agency')->where('status', 'published')
            ->whereBetween('created_at', [$to->subDays((int) config('performance.client_window_days'))->startOfDay(), $to->endOfDay()])->pluck('rating');
        $part = ['key' => 'client', 'label' => self::LABELS['client'], 'points' => $ratings->count(), 'score' => null, 'detail' => $ratings->count().' agency rating(s) in the last '.config('performance.client_window_days').' days.'];
        if ($ratings->count() >= (int) config('performance.min_points.client')) {
            $part['score'] = (int) round(($ratings->avg() - 1) / 4 * 100);
            $part['detail'] .= sprintf(' Average %.1f out of 5.', $ratings->avg());
        }

        return $part;
    }

    /**
     * When each ticket first reached "done", from its history.
     *
     * @param  list<int>  $ids
     * @return array<int, CarbonImmutable>
     */
    private function doneAt(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (TicketEvent::query()->whereIn('ticket_id', $ids)->where('type', 'status_changed')->where('payload->to', 'done')->orderBy('id')->get(['ticket_id', 'created_at']) as $event) {
            $out[$event->ticket_id] ??= CarbonImmutable::parse($event->created_at, config('app.timezone'));
        }

        return $out;
    }
}
