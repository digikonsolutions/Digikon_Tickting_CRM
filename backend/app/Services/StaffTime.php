<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How available people are over the next few days, for both kinds of suggestion: unbooked hours, approved leave and
 * what their profile says. Of leave only the dates are used, never the type or the reason.
 */
class StaffTime
{
    public function __construct(private WorkItemScheduler $scheduler) {}

    /**
     * For each person: the points their availability is worth, one line about free time, and anything to watch.
     *
     * @param  Collection<int, User>  $people  with employeeProfile loaded
     * @return array<int, array{points: int, free: string, warnings: list<string>}>
     */
    public function look(Collection $people): array
    {
        $points = config('ticket_suggestions.points');
        $days = max(1, (int) config('ticket_suggestions.window_days'));
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $until = $today->addDays($days - 1);
        $leave = LeaveRequest::query()
            ->whereIn('user_id', $people->pluck('id'))->where('status', 'approved')
            ->whereDate('start_date', '<=', $until->toDateString())->whereDate('end_date', '>=', $today->toDateString())
            ->orderBy('start_date')->get()->groupBy('user_id');

        $out = [];
        foreach ($people as $person) {
            $away = $leave->get($person->id, collect());
            $time = $this->freeTime($person, $today, $until, $away);
            $score = $time['capacity'] > 0 ? (int) round($points['free_time'] * $time['free'] / $time['capacity']) : 0;
            $warnings = [];

            $availability = $person->employeeProfile?->availability ?? 'available';
            if ($availability === 'unavailable') {
                $score += $points['unavailable'];
                $warnings[] = 'Marked as not available at the moment.';
            } elseif ($availability === 'partial') {
                $score += $points['partly_available'];
                $warnings[] = 'Marked as partly available.';
            }

            $now = $away->first(fn (LeaveRequest $l): bool => $l->start_date->toDateString() <= $today->toDateString() && ! $l->half_day);
            if ($now !== null) {
                $score += $points['away_today'];
                $warnings[] = 'Away until '.$now->end_date->format('j M').'.';
            } elseif (($next = $away->first()) !== null) {
                $score += $points['away_soon'];
                $warnings[] = $next->half_day
                    ? 'Away for half a day on '.$next->start_date->format('j M').'.'
                    : 'Away from '.$next->start_date->format('j M').' to '.$next->end_date->format('j M').'.';
            }

            $out[$person->id] = [
                'points' => $score,
                'free' => $time['free'] > 0
                    ? rtrim(rtrim(number_format($time['free'], 2, '.', ''), '0'), '.')." h not yet booked in the next {$days} days."
                    : "No free time in the next {$days} days.",
                'warnings' => $warnings,
            ];
        }

        return $out;
    }

    /**
     * Unbooked and total working hours of one person in the window. A day of approved leave holds nothing, half a day
     * of leave at most half of one.
     *
     * @param  Collection<int, LeaveRequest>  $leave
     * @return array{free: float, capacity: float}
     */
    private function freeTime(User $person, CarbonImmutable $from, CarbonImmutable $to, Collection $leave): array
    {
        $days = collect($this->scheduler->holdingLoans()->dailyAvailability($person, $from, $to));
        $daily = WorkItemScheduler::dailyCapacityUnits() / 100;
        $free = $days->sum(function (array $day) use ($leave, $daily): float {
            $away = $leave->first(fn (LeaveRequest $l): bool => $l->start_date->toDateString() <= $day['date'] && $l->end_date->toDateString() >= $day['date']);

            return match (true) {
                $away === null => (float) $day['available_hours'],
                (bool) $away->half_day => min((float) $day['available_hours'], $daily / 2),
                default => 0.0,
            };
        });

        return ['free' => round($free, 2), 'capacity' => $days->where('working_day', true)->count() * $daily];
    }
}
