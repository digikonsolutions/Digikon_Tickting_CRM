<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Notifications\ProjectsReportNotice;
use App\Services\ProjectAutomation;
use App\Services\ProjectHealth;
use App\Services\TicketHealth;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The scheduled project report, for agencies whose owner chose "Every Monday" or "First of the month" under Automation.
 * The owner gets the counts and the projects that need attention, and one line of ticket numbers; if the owner also chose to include clients, each client
 * gets a short plain-words status of their own projects only. No AI, no hours, no employee names. Each notice carries a
 * dedupe key for its period, so running the command again repeats nothing.
 */
class SendProjectReports extends Command
{
    protected $signature = 'projects:report {--dry-run : Show how many would be sent without sending}';

    protected $description = 'Send the scheduled project reports that agencies switched on';

    private const SHOWN = 6;

    public function handle(): int
    {
        $today = ProjectHealth::today();
        $sent = 0;
        Agency::query()->where('status', 'active')->whereNotNull('project_automation')->orderBy('id')->each(function (Agency $agency) use ($today, &$sent): void {
            $settings = ProjectAutomation::for($agency);
            $period = $this->period($settings['report_schedule'], $today);
            if ($period === null) {
                return;
            }
            $owner = User::query()->with('agency')->where('agency_id', $agency->id)->where('role', Role::AgencyOwner->value)->where('is_active', true)->orderBy('id')->first();
            if ($owner === null) {
                return;
            }
            $open = WorkItem::query()->where('agency_id', $agency->id)->whereIn('status', ProjectHealth::OPEN)->with('client')->orderBy('due_date')->get();
            $states = $open->mapWithKeys(fn (WorkItem $item): array => [$item->id => ProjectHealth::of($item, $today)['state']]);

            $sent += $this->send($owner, "projects-report:{$period}", 'Your project report', [...$this->ownerLines($open, $states), ...$this->ticketLine($agency->id, $today)], '/agency/projects');
            if ($settings['report_to_clients']) {
                $byClient = $open->groupBy('client_id');
                User::query()->where('agency_id', $agency->id)->where('role', Role::AgencyClient->value)->where('is_active', true)->orderBy('id')->each(function (User $client) use ($byClient, $states, $period, $today, &$sent): void {
                    $mine = $byClient->get($client->id);
                    if ($mine === null || $mine->isEmpty()) {
                        return;
                    }
                    $sent += $this->send($client, "projects-report:{$period}", 'Your project status', $this->clientLines($mine, $states, $today), '/agency/projects');
                });
            }
        });
        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent').": {$sent}");

        return self::SUCCESS;
    }

    /** The period a report belongs to today, or null when nothing is due: Mondays for weekly, the 1st for monthly. */
    private function period(string $schedule, CarbonImmutable $today): ?string
    {
        return match ($schedule) {
            'weekly' => $today->isMonday() ? 'w'.$today->format('o-W') : null,
            'monthly' => $today->day === 1 ? 'm'.$today->format('Y-m') : null,
            default => null,
        };
    }

    /** @return list<string> */
    private function ownerLines($open, $states): array
    {
        if ($open->isEmpty()) {
            return ['You have no open projects.'];
        }
        $count = fn (string $state): int => $states->filter(fn ($s) => $s === $state)->count();
        $lines = [sprintf('%d open %s: %d on track, %d at risk, %d late.', $open->count(), $open->count() === 1 ? 'project' : 'projects', $count('on_track'), $count('at_risk'), $count('late'))];
        $attention = $open->filter(fn (WorkItem $item) => in_array($states[$item->id], ['at_risk', 'late'], true))->values();
        foreach ($attention->take(self::SHOWN) as $item) {
            $lines[] = '- '.$item->title.' ('.($states[$item->id] === 'late' ? 'late' : 'at risk').($item->due_date ? ', due '.$item->due_date->format('j M') : '').')';
        }
        if ($attention->count() > self::SHOWN) {
            $lines[] = '…and '.($attention->count() - self::SHOWN).' more.';
        }

        return $lines;
    }

    /** @return list<string> One line of ticket numbers for the owner, or none if there are no open tickets. */
    private function ticketLine(int $agencyId, CarbonImmutable $today): array
    {
        $scope = fn () => Ticket::query()->where('agency_id', $agencyId);
        $open = $scope()->whereNotIn('status', TicketHealth::CLOSED)->count();
        if ($open === 0) {
            return [];
        }
        $count = fn (string $health): int => TicketHealth::apply($scope(), $health, $today)->count();
        $waiting = $scope()->whereIn('status', TicketHealth::WAITING)->count();
        $overdue = TicketHealth::reviewOverdue($scope(), $today)->count();
        $parts = [$waiting.' waiting on you'.($overdue > 0 ? ' ('.$overdue.' for '.TicketHealth::REVIEW_TARGET_DAYS.' days or more)' : ''), $count('late').' late', $count('stuck').' stuck', $count('at_risk').' at risk'];

        return [sprintf('%d open %s: %s.', $open, $open === 1 ? 'ticket' : 'tickets', implode(', ', $parts))];
    }

    /** @return list<string> In plain words a client can act on: no internal reasons, hours or names. */
    private function clientLines($mine, $states, CarbonImmutable $today): array
    {
        $lines = ['Where your '.($mine->count() === 1 ? 'project stands' : 'projects stand').':'];
        foreach ($mine->take(self::SHOWN) as $item) {
            $status = match ($states[$item->id]) {
                'late' => 'past the planned date',
                'at_risk' => 'may finish after the planned date',
                default => 'on schedule',
            };
            $lines[] = '- '.$item->title.': '.$status.($item->due_date ? ', due '.$item->due_date->format('j M') : '');
        }

        return $lines;
    }

    /** @param  list<string>  $lines */
    private function send(User $to, string $key, string $title, array $lines, string $path): int
    {
        if (DatabaseNotification::query()->where('notifiable_type', $to->getMorphClass())->where('notifiable_id', $to->id)->where('data->dedupe_key', $key)->exists()) {
            return 0;
        }
        if ($this->option('dry-run')) {
            return 1;
        }

        // One failed delivery must not stop the rest.
        return (int) rescue(function () use ($to, $key, $title, $lines, $path): bool {
            $to->notifyNow(new ProjectsReportNotice(['kind' => 'projects_report', 'dedupe_key' => $key, 'title' => $title, 'body' => $lines[0], 'url_path' => $path, 'lines' => $lines]));

            return true;
        }, false);
    }
}
