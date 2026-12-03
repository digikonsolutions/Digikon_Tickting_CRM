<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\DailyReminder;
use App\Services\DailySummary;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Once each working morning, every agency owner and client with something to look at is told so. An in-app notice only,
 * no email and no AI. Each carries a dedupe key, so running the command again never repeats one.
 */
class SendDailySummary extends Command
{
    protected $signature = 'summary:daily {--dry-run : Show how many would be sent without sending}';

    protected $description = 'Remind agency owners and clients of the tickets that need them (in the app only)';

    public function handle(DailySummary $summary): int
    {
        $sent = 0;
        $people = User::query()->with('agency')->whereIn('role', [Role::AgencyOwner->value, Role::AgencyClient->value])
            ->where('is_active', true)->whereHas('agency', fn ($q) => $q->where('status', 'active'))->orderBy('id');

        foreach ($people->get() as $person) {
            $report = $summary->build($person);
            if ($report['total'] === 0) {
                continue;
            }
            $key = "daily-summary:{$report['date']}";
            if (DatabaseNotification::query()->where('notifiable_type', $person->getMorphClass())->where('notifiable_id', $person->id)->where('data->dedupe_key', $key)->exists()) {
                continue;
            }
            // One failed delivery must not stop the rest.
            $sent += $this->option('dry-run') ? 1 : (int) rescue(function () use ($person, $key, $report): bool {
                $person->notifyNow(new DailyReminder(['kind' => 'daily', 'dedupe_key' => $key, 'title' => 'Your daily summary', 'body' => $report['headline'], 'url_path' => '/agency/dashboard']));

                return true;
            }, false);
        }

        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent').": {$sent}");

        return self::SUCCESS;
    }
}
