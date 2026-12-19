<?php

namespace App\Services\Brief;

use Carbon\CarbonImmutable;

/**
 * The facts behind "Today's brief", decided by plain rules from numbers the dashboard already has: what is at risk,
 * what is coming, what changed since last week. Each fact carries its own sentence (shown as is when no AI is on),
 * a severity, the page that proves it, and the people it names. The AI may only reword these; it decides nothing.
 */
class BriefFacts
{
    private const RANK = ['danger' => 0, 'warning' => 1, 'info' => 2, 'good' => 3];

    public const MAX_FACTS = 6;

    /**
     * @param  array<string, mixed>  $dashboard  the owner dashboard payload
     * @param  array<string, int|float>  $now  today's snapshot numbers
     * @param  array{day: string, metrics: array<string, int|float>}|null  $weekAgo
     * @param  array{day: string, metrics: array<string, int|float>}|null  $twoWeeksAgo
     * @return list<array{key: string, severity: string, text: string, link: string, people: list<string>}>
     */
    public static function build(array $dashboard, array $now, ?array $weekAgo, ?array $twoWeeksAgo, CarbonImmutable $today): array
    {
        $facts = array_values(array_filter([
            self::hours($dashboard['limits']['hours'] ?? null, $today),
            self::contract($dashboard['contract'] ?? null),
            self::overdue((int) ($now['overdue_projects'] ?? 0)),
            self::dueSoon($dashboard['needs_attention'] ?? []),
            self::waiting((int) ($now['tickets_waiting_on_you'] ?? 0)),
            self::overloaded($dashboard['employees'] ?? [], $today),
            self::finished($now, $weekAgo, $twoWeeksAgo),
            self::freeTime($dashboard['employees'] ?? [], $today),
        ]));
        usort($facts, fn (array $a, array $b): int => self::RANK[$a['severity']] <=> self::RANK[$b['severity']]);

        if (! array_filter($facts, fn (array $f): bool => in_array($f['severity'], ['danger', 'warning'], true))) {
            array_unshift($facts, self::fact('all_clear', 'good', 'Nothing needs you urgently today: no project is overdue and no ticket is waiting on you.', '/agency/projects'));
        }

        return array_slice($facts, 0, self::MAX_FACTS);
    }

    /** The one-line summary used when no AI writes one. */
    public static function headline(array $facts): string
    {
        $urgent = count(array_filter($facts, fn (array $f): bool => $f['severity'] === 'danger'));
        $soon = count(array_filter($facts, fn (array $f): bool => $f['severity'] === 'warning'));

        return match (true) {
            $urgent > 0 => $urgent.' '.($urgent === 1 ? 'thing needs' : 'things need').' you today'.($soon > 0 ? ", and {$soon} more to watch." : '.'),
            $soon > 0 => $soon.' '.($soon === 1 ? 'thing' : 'things').' to keep an eye on today.',
            default => 'All on track today.',
        };
    }

    // ---- the rules -------------------------------------------------------------------------------------------------

    private static function hours(?array $hours, CarbonImmutable $today): ?array
    {
        if ($hours === null || ($hours['allowed'] ?? null) === null || (float) $hours['allowed'] <= 0) {
            return null;
        }
        $allowed = (float) $hours['allowed'];
        $used = (float) $hours['used'];
        if (! empty($hours['reached'])) {
            return self::fact('hours', 'danger', 'All '.self::h($allowed).' of included hours are used for this period.', '/agency/dashboard#plan');
        }
        $percent = (int) round($used / $allowed * 100);
        $runOut = isset($hours['projected_run_out']) && $hours['projected_run_out'] ? CarbonImmutable::parse($hours['projected_run_out']) : null;
        $end = isset($hours['period_end']) && $hours['period_end'] ? CarbonImmutable::parse($hours['period_end']) : null;
        if ($runOut !== null && $end !== null && $runOut->lessThan($end)) {
            $early = (int) $runOut->diffInDays($end);
            $soon = (int) $today->diffInDays($runOut, false) <= 7;

            return self::fact('hours', $soon ? 'danger' : 'warning',
                'At about '.self::h((float) ($hours['burn_rate_per_day'] ?? 0)).' a day, the included hours run out around '.self::day($runOut).', '
                .$early.' '.($early === 1 ? 'day' : 'days').' before the period ends ('.$percent.'% used so far).', '/agency/dashboard#plan');
        }

        return $percent >= 50
            ? self::fact('hours', 'info', self::h($used).' of '.self::h($allowed).' included hours used ('.$percent.'%), on pace to last the period.', '/agency/dashboard#plan')
            : null;
    }

    private static function contract(?array $contract): ?array
    {
        $days = $contract['days_remaining'] ?? null;
        if ($days === null || $days < 0 || $days > 30) {
            return null;
        }

        return self::fact('contract', $days <= 7 ? 'danger' : 'warning', 'Your contract ends in '.$days.' '.($days === 1 ? 'day' : 'days').'.', '/agency/dashboard#plan');
    }

    private static function overdue(int $count): ?array
    {
        return $count > 0
            ? self::fact('overdue', 'danger', $count.' '.($count === 1 ? 'project is' : 'projects are').' past the due date.', '/agency/projects?health=overdue')
            : null;
    }

    private static function dueSoon(array $attention): ?array
    {
        $item = collect($attention)->firstWhere('type', 'due_soon_projects');

        return $item === null ? null : self::fact('due_soon', 'warning', $item['count'].' '.($item['count'] === 1 ? 'project is' : 'projects are').' due within 48 hours.', '/agency/projects?health=at_risk');
    }

    private static function waiting(int $count): ?array
    {
        return $count > 0
            ? self::fact('waiting', 'warning', $count.' '.($count === 1 ? 'ticket waits' : 'tickets wait').' for your review or answer.', '/agency/tickets?waiting=you')
            : null;
    }

    /** People booked over a working day, from today to the end of the week (the two worst). */
    private static function overloaded(array $employees, CarbonImmutable $today): ?array
    {
        $over = [];
        foreach ($employees as $employee) {
            $perDay = self::perDay($employee);
            foreach ($employee['days'] ?? [] as $day) {
                $date = CarbonImmutable::parse($day['date']);
                if ($perDay <= 0 || $date->lessThan($today) || (float) $day['hours'] <= $perDay * 1.05) {
                    continue;
                }
                $over[] = ['name' => (string) $employee['name'], 'date' => $date, 'hours' => (float) $day['hours'], 'per_day' => $perDay];
            }
        }
        if ($over === []) {
            return null;
        }
        usort($over, fn (array $a, array $b): int => ($b['hours'] - $b['per_day']) <=> ($a['hours'] - $a['per_day']));
        $parts = array_map(fn (array $o): string => $o['name'].' is booked '.self::h($o['hours']).' on '.$o['date']->format('D j M').' (a '.self::h($o['per_day']).' day)', array_slice($over, 0, 2));
        $more = count($over) - 2;

        return self::fact('overloaded', 'warning', implode('; ', $parts).($more > 0 ? '; and '.$more.' more '.($more === 1 ? 'day' : 'days').' over.' : '.'), '/agency/employees',
            array_values(array_unique(array_column(array_slice($over, 0, 2), 'name'))));
    }

    /** Tickets finished in the last 7 days, against the 7 before when both are known. */
    private static function finished(array $now, ?array $weekAgo, ?array $twoWeeksAgo): ?array
    {
        if ($weekAgo === null) {
            return null;
        }
        $done = max(0, (int) $now['tickets_done_total'] - (int) ($weekAgo['metrics']['tickets_done_total'] ?? 0));
        $before = $twoWeeksAgo === null ? null : max(0, (int) ($weekAgo['metrics']['tickets_done_total'] ?? 0) - (int) ($twoWeeksAgo['metrics']['tickets_done_total'] ?? 0));
        $text = $done.' '.($done === 1 ? 'ticket was' : 'tickets were').' finished in the last 7 days'.($before === null ? '.' : ' ('.$before.' the week before).');
        $severity = $before !== null && $before > 0 && $done < $before * 0.6 ? 'warning' : ($done > 0 ? 'good' : 'info');

        return self::fact('finished', $severity, $text, '/agency/reports?tab=tickets');
    }

    /** Hours the team can still take on this week, when that is a real amount (room to sell). */
    private static function freeTime(array $employees, CarbonImmutable $today): ?array
    {
        $free = 0.0;
        foreach ($employees as $employee) {
            $perDay = self::perDay($employee);
            foreach ($employee['days'] ?? [] as $day) {
                $date = CarbonImmutable::parse($day['date']);
                if ($date->greaterThanOrEqualTo($today) && ! $date->isSunday()) {
                    $free += max(0.0, $perDay - (float) $day['hours']);
                }
            }
        }

        return $free >= 6 ? self::fact('free_time', 'info', 'Your team still has about '.self::h(round($free)).' free this week.', '/agency/employees') : null;
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------

    private static function perDay(array $employee): float
    {
        $working = count(array_filter($employee['days'] ?? [], fn (array $d): bool => ! CarbonImmutable::parse($d['date'])->isSunday())) ?: 6;

        return (float) ($employee['budget_hours'] ?? 0) / $working;
    }

    /** @return array{key: string, severity: string, text: string, link: string, people: list<string>} */
    private static function fact(string $key, string $severity, string $text, string $link, array $people = []): array
    {
        return ['key' => $key, 'severity' => $severity, 'text' => $text, 'link' => $link, 'people' => $people];
    }

    private static function h(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.').' h';
    }

    private static function day(CarbonImmutable $date): string
    {
        return $date->format('D j M');
    }
}
