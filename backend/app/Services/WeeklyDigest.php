<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;

/**
 * The owner's weekly look back and ahead, in plain sentences, from the database by plain rules: no AI, nothing leaves
 * the system. Counts only. Owner's own agency only.
 */
class WeeklyDigest
{
    /**
     * @return array{week: string, lines: list<string>, headline: string|null}
     */
    public function build(User $owner, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $agency = (int) $owner->agency_id;
        $since = $now->subDays(7);
        $today = $now->setTimezone((string) config('app.timezone'))->startOfDay();

        $ticketsDone = Ticket::query()->where('agency_id', $agency)->whereNull('type')->where('status', 'done')->where('updated_at', '>=', $since)->count();
        $projectsDone = WorkItem::query()->where('agency_id', $agency)->where('status', 'completed')->where('completed_at', '>=', $since)->count();
        $due = WorkItem::query()->where('agency_id', $agency)->whereIn('status', ['scheduled', 'in_progress'])
            ->whereDate('due_date', '>=', $today->toDateString())->whereDate('due_date', '<=', $today->addDays(7)->toDateString())->count();
        $risk = collect(app(DailySummary::class)->build($owner, $now)['sections'])->firstWhere('key', 'at_risk')['count'] ?? 0;
        $hours = (float) app(AgencyInsights::class)->usage($agency)['week_hours'];

        $back = array_filter([
            $ticketsDone > 0 ? $this->plural($ticketsDone, 'ticket').' finished' : null,
            $projectsDone > 0 ? $this->plural($projectsDone, 'project').' completed' : null,
        ]);
        $ahead = array_filter([
            $due > 0 ? $this->plural($due, 'project').' due' : null,
            $risk > 0 ? "{$risk} may miss ".($risk === 1 ? 'its' : 'their').' date' : null,
            $hours > 0 ? rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.').' h booked this week' : null,
        ]);
        $lines = array_values(array_filter([
            $back === [] ? null : 'Last 7 days: '.implode(', ', $back).'.',
            $ahead === [] ? null : 'Next 7 days: '.implode(', ', $ahead).'.',
        ]));

        return ['week' => $now->format('o-\WW'), 'lines' => $lines, 'headline' => $lines === [] ? null : implode(' ', $lines)];
    }

    private function plural(int $count, string $noun): string
    {
        return "{$count} {$noun}".($count === 1 ? '' : 's');
    }
}
