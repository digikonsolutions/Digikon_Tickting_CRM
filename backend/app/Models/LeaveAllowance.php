<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveAllowance extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['days' => 'float'];
    }
}
