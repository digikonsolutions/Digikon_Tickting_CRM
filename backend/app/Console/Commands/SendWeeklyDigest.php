<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\WeeklyDigestNotice;
use App\Services\AgencyInsights;
use App\Services\Reports\ReportInsights;
use App\Services\Reports\ReportScope;
use App\Services\WeeklyDigest;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Once a week, every agency owner with something to look back on or ahead to is told so in plain sentences: in the
 * app always, by email only if they turned "Weekly digest" email on. No AI. Each carries a dedupe key for its week,
 * so running the command again repeats nothing.
 */
class SendWeeklyDigest extends Command
{
    protected $signature = 'digest:weekly {--dry-run : Show how many would be sent without sending}';

    protected $description = 'Tell agency owners how the last week went and what is due next';

    private const NUMBERS = [
        'tickets_done' => 'Tickets finished',
        'projects_completed' => 'Projects completed',
        'hours_logged' => 'Hours logged',
        'tickets_created' => 'Tickets created',
    ];

    public function handle(WeeklyDigest $digest, ReportInsights $insights): int
    {
        $sent = 0;
        $owners = User::query()->with('agency')->where('role', Role::AgencyOwner->value)->where('is_active', true)
            ->whereHas('agency', fn ($q) => $q->where('status', 'active'))->orderBy('id');

        foreach ($owners->get() as $owner) {
            $report = $digest->build($owner);
            if ($report['headline'] === null) {
                continue;
            }
            $key = "weekly-digest:{$report['week']}";
            if (DatabaseNotification::query()->where('notifiable_type', $owner->getMorphClass())->where('notifiable_id', $owner->id)->where('data->dedupe_key', $key)->exists()) {
                continue;
            }
            // One failed delivery must not stop the rest.
            $sent += $this->option('dry-run') ? 1 : (int) rescue(function () use ($owner, $key, $report, $insights): bool {
                $owner->notifyNow(new WeeklyDigestNotice([
                    'kind' => 'weekly', 'dedupe_key' => $key, 'title' => 'Your week', 'body' => $report['headline'], 'url_path' => '/agency/dashboard',
                    'lines' => $report['lines'], 'numbers' => $this->numbers($owner, $insights),
                ]));

                return true;
            }, false);
        }

        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent').": {$sent}");

        return self::SUCCESS;
    }

    /** @return list<string> e.g. "Tickets finished: 12 (8 the week before)" */
    private function numbers(User $owner, ReportInsights $insights): array
    {
        $today = AgencyInsights::today();
        $scope = ReportScope::fromUser($owner);
        $now = $insights->metrics($today->subDays(6), $today, $scope);
        $before = $insights->metrics($today->subDays(13), $today->subDays(7), $scope);
        $lines = [];
        foreach (self::NUMBERS as $key => $label) {
            if ((float) $now[$key] == 0.0 && (float) $before[$key] == 0.0) {
                continue;
            }
            $unit = $key === 'hours_logged' ? ' h' : '';
            $format = fn (int|float $v): string => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.').$unit;
            $lines[] = "{$label}: {$format($now[$key])} ({$format($before[$key])} the week before)";
        }

        return $lines;
    }
}
