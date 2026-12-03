<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An agency's ad account that the team works in by invitation. No password is ever stored. */
class AdAccount extends Model
{
    public const PLATFORMS = ['meta' => 'Meta ads', 'google' => 'Google ads'];

    public const ACCESS = ['waiting' => 'Invitation needed', 'invited' => 'Invitation sent', 'active' => 'Access working', 'ended' => 'Access ended'];

    protected $fillable = ['agency_id', 'end_client_id', 'platform', 'name', 'account_ref', 'access_status', 'monthly_budget', 'currency', 'note', 'tasks_made_at', 'created_by_id'];

    protected $attributes = ['access_status' => 'waiting', 'currency' => 'USD'];

    protected function casts(): array
    {
        return ['monthly_budget' => 'float', 'tasks_made_at' => 'datetime'];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(AdReport::class)->orderByDesc('month');
    }
}
