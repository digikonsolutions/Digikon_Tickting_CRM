<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\DailyReminder;
use App\Services\WeeklyDigest;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Once a week, every agency owner with something to look back on or ahead to is told so in plain sentences. An in-app
 * notice only, no email and no AI. Each carries a dedupe key for its week, so running the command again repeats nothing.
 */
class SendWeeklyDigest extends Command
{
    protected $signature = 'digest:weekly {--dry-run : Show how many would be sent without sending}';

    protected $description = 'Tell agency owners how the last week went and what is due next (in the app only)';

    public function handle(WeeklyDigest $digest): int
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
            $sent += $this->option('dry-run') ? 1 : (int) rescue(function () use ($owner, $key, $report): bool {
                $owner->notifyNow(new DailyReminder(['kind' => 'weekly', 'dedupe_key' => $key, 'title' => 'Your week', 'body' => $report['headline'], 'url_path' => '/agency/dashboard']));

                return true;
            }, false);
        }

        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent').": {$sent}");

        return self::SUCCESS;
    }
}
