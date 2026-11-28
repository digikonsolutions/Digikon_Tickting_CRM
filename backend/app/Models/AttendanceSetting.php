<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The organisation's attendance rules. There is one row; `current()` creates it from the config defaults. */
class AttendanceSetting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'workdays' => 'array',
            'previous_workdays' => 'array',
            'workdays_since' => 'date:Y-m-d',
            'overtime_enabled' => 'boolean',
            'reminders_enabled' => 'boolean',
            'access_enabled' => 'boolean',
        ];
    }

    public static function current(): self
    {
        // refresh(): a freshly created row only knows what was passed in, not the column defaults (like `access_enabled`).
        return self::query()->first() ?? self::create(config('attendance.defaults'))->refresh();
    }
}
