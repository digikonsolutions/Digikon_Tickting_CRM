<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A one-time challenge a phone has to sign. */
class AttendanceChallenge extends Model
{
    protected $guarded = [];

    protected $hidden = ['challenge'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
