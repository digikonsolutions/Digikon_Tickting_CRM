<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A phone or work computer an employee confirms attendance with. Pending until approved; revoked ones are kept as history. */
class AttendancePhone extends Model
{
    protected $guarded = [];

    protected $hidden = ['record', 'credential_hash'];

    protected function casts(): array
    {
        return [
            'backup_eligible' => 'boolean',
            'backed_up' => 'boolean',
            'approved_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Phones or work computers: they share one table, told apart by kind. */
    public function scopeOfKind(Builder $query, string $kind): void
    {
        $query->where('kind', $kind);
    }

    /** Approved and still switched on: the only phones that can confirm a punch. */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNotNull('approved_at')->whereNull('revoked_at');
    }

    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('approved_at')->whereNull('revoked_at');
    }

    public function state(): string
    {
        return $this->revoked_at ? 'revoked' : ($this->approved_at ? 'approved' : 'pending');
    }
}
