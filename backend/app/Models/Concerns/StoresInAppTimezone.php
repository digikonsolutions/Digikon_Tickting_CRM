<?php

namespace App\Models\Concerns;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Attendance times are often built in the team's timezone ("10:00 in Karachi"). The database holds them in the app's
 * timezone, and Eloquent would otherwise write the local clock time as it stands, hours away from the real moment.
 */
trait StoresInAppTimezone
{
    public function fromDateTime($value)
    {
        if ($value instanceof DateTimeInterface) {
            $value = CarbonImmutable::instance($value)->setTimezone(config('app.timezone'));
        }

        return parent::fromDateTime($value);
    }
}
