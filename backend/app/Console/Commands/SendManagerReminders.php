<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\TicketLoan;
use App\Models\User;
use App\Notifications\WorkReminder;
use App\Services\Manager\ManagerDay;
use App\Services\Manager\ManagerFigures;
use App\Services\Manager\ManagerProjects;
use App\Services\Manager\TicketLoans;
use App\Services\Support\StaffCapability;
use App\Services\WorkItemScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Short days are noticed without anyone checking by hand (docs/manager-workspace-plan.md, phase 5): at midday what is
 * still to fill, at the end of the day how it went, and on Monday the week before, to each manager and in one line per
 * manager to the administrators. A day with nothing to say sends nothing. Dedupe keys make a second run harmless.
 */
class SendManagerReminders extends Command
{
    protected $signature = 'manager:remind {moment : midday, end, week or loans}';

    protected $description = 'Tell managers about short days in their team, and send the weekly figures';

    private const NAMED = 5;

    private int $sent = 0;

    public function handle(ManagerDay $days, ManagerFigures $figures, WorkItemScheduler $scheduler): int
    {
        $moment = (string) $this->argument('moment');
        if (! in_array($moment, ['midday', 'end', 'week', 'loans'], true)) {
            $this->error('Use midday, end, week or loans.');

            return self::INVALID;
        }
        $this->sent = 0;
        $today = $days->today();

        if ($moment === 'loans') {
            $this->loans(app(TicketLoans::class));
        } elseif ($moment === 'week') {
            $this->weekly($figures, $today->startOfWeek(CarbonImmutable::MONDAY)->subWeek());
        } elseif ($scheduler->skipReason($today, [...$scheduler->dateContext(), 'before_cutoff' => true]) === null) {
            foreach ($this->managers() as $manager) {
                $this->daily($manager, $moment, $days->day($manager, $today));
            }
        }
        $this->info("Sent: {$this->sent}");

        return self::SUCCESS;
    }

    /** A lent ticket whose helper's own agency now needs the hours: whoever manages it is told to move it. */
    private function loans(TicketLoans $loans): void
    {
        foreach (TicketLoan::query()->whereNull('ended_at')->with(['ticket.workItem', 'helper'])->get() as $loan) {
            $days = $loans->conflicts($loan);
            $project = $loan->ticket->workItem;
            if ($days === [] || $project === null) {
                continue;
            }
            $manager = $this->managers()->first(fn (User $user): bool => app(ManagerProjects::class)->manages($user, $project));
            if ($manager === null) {
                continue;
            }
            $when = $this->named(collect($days)->map(fn (string $date): string => CarbonImmutable::parse($date)->format('D j M')));
            $this->notify($manager, "manager:loan:{$loan->id}:".implode(',', $days), 'A lent ticket needs moving',
                "{$loan->helper->name} no longer has the time on {$when}. Take “{$loan->ticket->title}” back or lend it to someone else.", "/manager?date={$days[0]}");
        }
    }

    /** @return Collection<int, User> the people who look after at least one agency and may open the screen */
    private function managers(): Collection
    {
        return User::query()->where('is_active', true)
            ->whereIn('id', DB::table('agency_profiles')->whereNotNull('account_manager_id')->select('account_manager_id'))
            ->orderBy('name')->get()
            ->filter(fn (User $user): bool => StaffCapability::managesAgencies($user))->values();
    }

    /** @param array<string, mixed> $day */
    private function daily(User $manager, string $moment, array $day): void
    {
        $people = collect($day['people']);
        $short = $people->map(fn (array $p): ?string => match ($p['state']) {
            'room' => "{$p['employee']['name']} {$this->hours($p['free'])} free",
            'no_tickets' => "{$p['employee']['name']} {$this->hours($p['without_ticket'])} without a ticket",
            'clash' => "{$p['employee']['name']} booked past their day",
            default => null,
        })->filter()->values();
        $silent = $moment === 'end'
            ? $people->filter(fn (array $p): bool => $p['day'] > 0 && $p['booked'] > 0 && $p['worked'] == 0)->map(fn (array $p): string => $p['employee']['name'])->values()
            : collect();
        if ($short->isEmpty() && $silent->isEmpty()) {
            return;
        }

        $parts = [];
        if ($short->isNotEmpty()) {
            $parts[] = "{$short->count()} of {$people->count()} people ".($moment === 'midday' ? 'still need work today' : 'had a short day').': '.$this->named($short).'.';
        }
        if ($moment === 'end') {
            if ($silent->isNotEmpty()) {
                $parts[] = 'No time logged: '.$this->named($silent).'.';
            }
            $parts[] = "{$this->hours($day['totals']['worked'])} worked of {$this->hours($day['totals']['booked'])} booked.";
        }
        $this->notify($manager, "manager:{$moment}:{$day['date']}", $moment === 'midday' ? 'Hours still to fill today' : 'How today went', implode(' ', $parts), '/manager');
    }

    private function weekly(ManagerFigures $figures, CarbonImmutable $monday): void
    {
        $from = $monday->toDateString();
        $lines = [];
        foreach ($this->managers() as $manager) {
            $week = $figures->week($manager, $monday);
            if ($week === null || $week['people'] === []) {
                continue;
            }
            $summary = "{$week['short_days']['count']} of {$week['short_days']['of']} working days were short, "
                ."{$this->hours($week['hours']['worked'])} worked of {$this->hours($week['hours']['booked'])} booked, "
                .($week['on_time']['of'] > 0 ? "{$week['on_time']['count']} of {$week['on_time']['of']} due tickets on time, " : 'no tickets due, ')
                ."{$week['overdue']} overdue now, {$week['rework']['count']} sent back in review.";
            $this->notify($manager, "manager:week:{$from}", 'Your team last week', ucfirst($summary), "/manager?view=week&date={$from}");
            $lines[] = "{$manager->name}: {$week['short_days']['count']} of {$week['short_days']['of']} days short, {$week['overdue']} overdue";
        }
        if ($lines === []) {
            return;
        }
        foreach (User::query()->where('role', Role::Admin->value)->where('is_active', true)->get() as $admin) {
            $this->notify($admin, "manager:week-all:{$from}", 'Managers last week', $this->named(collect($lines), '; ').'.', "/admin/managers?view=week&date={$from}");
        }
    }

    /** @param Collection<int, string> $items */
    private function named(Collection $items, string $glue = ', '): string
    {
        $more = $items->count() - self::NAMED;

        return $items->take(self::NAMED)->implode($glue).($more > 0 ? " and {$more} more" : '');
    }

    private function hours(int|float $hours): string
    {
        return rtrim(rtrim(number_format((float) $hours, 2, '.', ''), '0'), '.').' h';
    }

    private function notify(User $user, string $key, string $title, string $body, string $path): void
    {
        if (DatabaseNotification::query()->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->where('data->dedupe_key', $key)->exists()) {
            return;
        }
        // One failed delivery must not stop the rest; the next run tries it again.
        $this->sent += (int) rescue(function () use ($user, $key, $title, $body, $path): bool {
            $user->notifyNow(new WorkReminder(['kind' => 'manager', 'dedupe_key' => $key, 'title' => $title, 'body' => $body, 'url_path' => $path]));

            return true;
        }, false);
    }
}
