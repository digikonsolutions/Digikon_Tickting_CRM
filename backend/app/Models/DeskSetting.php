<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One agency's away desk: whether it is on, and when the owner is away (see App\Services\AwayDesk\Availability). */
class DeskSetting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'away_now' => 'boolean', 'email_urgent' => 'boolean', 'work_days' => 'array'];
    }
}
