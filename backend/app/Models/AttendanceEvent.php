<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }

    public function phone(): BelongsTo
    {
        return $this->belongsTo(AttendancePhone::class, 'phone_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(AttendancePolicyGroup::class, 'group_id');
    }
}
