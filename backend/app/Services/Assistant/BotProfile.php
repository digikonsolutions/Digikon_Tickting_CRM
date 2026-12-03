<?php

namespace App\Services\Assistant;

use App\Enums\Role;
use App\Models\User;
use App\Services\AgencyBrandingPresenter;
use App\Services\AwayDesk\Availability;
use App\Services\Support\SlaCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Who the assistant is to one agency owner or client: its name, what it can start, what it never does, and whether the
 * people behind it are there now. The assistant itself is always on; the people are not.
 */
class BotProfile
{
    private const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    public function __construct(private Availability $desk) {}

    /** @return array<string, mixed> */
    public function for(User $user, ?CarbonImmutable $now = null): array
    {
        $team = $user->agency ? AgencyBrandingPresenter::displayName($user->agency) : 'your team';

        return [
            'name' => match ($user->role) { Role::Admin => 'Admin assistant', Role::Employee => 'Work assistant', default => "{$team} assistant" },
            'support' => $this->support($now ?? CarbonImmutable::now()),
            'actions' => $this->actions($user),
            'agency' => $this->agency($user, $team),
            'cannot' => array_values(config('assistant_bot.cannot', [])),
        ];
    }

    /** The flows this person is offered. @return list<array{key: string, title: string, hint: string}> */
    public function actions(User $user): array
    {
        $actions = [];
        foreach (config('assistant_bot.flows', []) as $key => $flow) {
            if (in_array($user->role->value, $flow['roles'], true)) {
                $actions[] = ['key' => $key, 'title' => $flow['title'], 'hint' => $flow['hint']];
            }
        }

        return $actions;
    }

    /** "Mon to Sat, 10:00 to 17:00 (Asia/Karachi)", from the support settings. */
    public function supportHours(): string
    {
        $days = array_values(array_map('intval', (array) config('support.hours.days', [])));
        sort($days);
        $inARow = count($days) > 2 && $days[count($days) - 1] - $days[0] === count($days) - 1;
        $when = $inARow ? self::DAYS[$days[0]].' to '.self::DAYS[$days[count($days) - 1]] : implode(', ', array_map(fn (int $d): string => self::DAYS[$d] ?? (string) $d, $days));

        return $when.', '.config('support.hours.start').' to '.config('support.hours.end').' ('.config('support.timezone').')';
    }

    /** Whether the support team is working now, and when it next is. @return array{open: bool, note: string} */
    private function support(CarbonImmutable $now): array
    {
        $calculator = SlaCalculator::fromConfig();
        if ($calculator->isBusinessTime($now)) {
            return ['open' => true, 'note' => 'The support team is working now.'];
        }
        $next = $calculator->addBusinessMinutes($now, 0)->setTimezone((string) config('support.timezone'));

        return ['open' => false, 'note' => 'The support team is away. Back '.$next->format('D j M, H:i').' ('.config('support.timezone').'). What you send now is saved for them.'];
    }

    /**
     * A client's own agency: whether they can write to it, and whether it is there.
     *
     * @return array{name: string, away: bool}|null
     */
    private function agency(User $user, string $team): ?array
    {
        if ($user->role !== Role::AgencyClient || $user->agency_id === null || ! Schema::hasTable('desk_settings')) {
            return null;
        }
        $settings = $this->desk->settings($user->agency_id);

        return $settings->enabled ? ['name' => $team, 'away' => $this->desk->isAway($settings)] : null;
    }
}
