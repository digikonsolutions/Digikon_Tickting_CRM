<?php

namespace App\Console\Commands;

use App\Notifications\DailyReminder;
use App\Services\Team\TeamDueSummary;
use App\Services\Team\TeamRepeats;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Once each working morning, each assignee and department lead with team tasks due today or overdue gets one notice in the
 * app. It carries a dedupe key, so running the command again never repeats it.
 */
class SendTeamDailySummary extends Command
{
    protected $signature = 'team:daily-summary {--dry-run : Show how many would be sent without sending}';

    protected $description = 'Tell assignees and department leads about team tasks due today or overdue (in the app only)';

    public function handle(TeamDueSummary $summary, TeamRepeats $repeats): int
    {
        $today = $repeats->today();
        $key = 'team-due:'.$today->toDateString();
        $sent = 0;

        foreach ($summary->build($today) as ['user' => $person, 'body' => $body]) {
            if (DatabaseNotification::query()->where('notifiable_type', $person->getMorphClass())->where('notifiable_id', $person->id)->where('data->dedupe_key', $key)->exists()) {
                continue;
            }
            // One failed delivery must not stop the rest.
            $sent += $this->option('dry-run') ? 1 : (int) rescue(function () use ($person, $key, $body): bool {
                $person->notifyNow(new DailyReminder(['kind' => 'team_due', 'dedupe_key' => $key, 'title' => 'Team tasks due today and overdue', 'body' => $body, 'url_path' => '/team']));

                return true;
            }, false);
        }

        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent').": {$sent}");

        return self::SUCCESS;
    }
}
