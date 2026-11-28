<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What an employee says they are doing while the computer may look unused. It ends by itself. */
class WorkStatus extends Model
{
    public const KINDS = ['meeting' => 'In a meeting', 'outside' => 'Working outside the app'];

    public const MINUTES = [15, 30, 60, 120, 240];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ends_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where('ends_at', '>', now());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return ['kind' => $this->kind, 'label' => self::KINDS[$this->kind] ?? $this->kind, 'note' => $this->note, 'until' => $this->ends_at?->toIso8601String()];
    }
}
