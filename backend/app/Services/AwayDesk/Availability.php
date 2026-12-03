<?php

namespace App\Services\AwayDesk;

use App\Models\DeskSetting;
use Carbon\CarbonImmutable;

/** An agency's away desk settings, and whether the owner is away right now. */
class Availability
{
    /** The saved settings, or unsaved ones with the desk switched off. */
    public function settings(int $agencyId): DeskSetting
    {
        return DeskSetting::query()->where('agency_id', $agencyId)->first() ?? new DeskSetting([
            'agency_id' => $agencyId, 'enabled' => false, 'away_now' => false, 'email_urgent' => false,
            'timezone' => (string) config('support.timezone', config('app.timezone')),
        ] + config('away_desk.defaults'));
    }

    /**
     * Away when the owner says so, or outside their working hours. Hours that end before they start run overnight, and
     * belong to the day they start on.
     */
    public function isAway(DeskSetting $settings, ?CarbonImmutable $now = null): bool
    {
        if ($settings->away_now) {
            return true;
        }
        $local = ($now ?? CarbonImmutable::now())->setTimezone($settings->timezone);
        [$time, $from, $to] = [$local->format('H:i'), $settings->work_start, $settings->work_end];
        $days = array_map('intval', $settings->work_days);
        $today = in_array($local->dayOfWeekIso, $days, true);

        if ($from < $to) {
            return ! ($today && $time >= $from && $time < $to);
        }
        $startedYesterday = in_array($local->subDay()->dayOfWeekIso, $days, true);

        return ! (($today && $time >= $from) || ($startedYesterday && $time < $to));
    }
}
