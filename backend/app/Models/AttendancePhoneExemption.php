<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Permission to record attendance without the phone check, with a reason and optionally an end date. */
class AttendancePhoneExemption extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['ends_on' => 'date:Y-m-d', 'ended_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Still in force on the given day (Y-m-d). */
    public function scopeActive(Builder $query, string $today): void
    {
        $query->whereNull('ended_at')->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
    }
}
