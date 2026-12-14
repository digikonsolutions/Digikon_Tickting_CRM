<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message that was stopped, or held for the account manager, because it may carry contact details. */
class MessageCheck extends Model
{
    protected $fillable = ['ticket_id', 'user_id', 'body', 'outcome', 'reasons', 'source', 'topic', 'status'];

    protected function casts(): array
    {
        return ['reasons' => 'array', 'decided_at' => 'datetime'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
