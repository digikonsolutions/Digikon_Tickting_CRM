<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An agency's key numbers on one day (see App\Services\Brief\AgencySnapshots). */
class AgencyDailySnapshot extends Model
{
    protected $fillable = ['agency_id', 'day', 'metrics'];

    protected function casts(): array
    {
        return ['day' => 'date', 'metrics' => 'array'];
    }
}
