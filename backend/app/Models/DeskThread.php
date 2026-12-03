<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The one conversation between an agency and one of its clients at the away desk. */
class DeskThread extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'needs_owner' => 'boolean', 'urgent' => 'boolean', 'awaiting_details' => 'boolean',
            'bot_quiet_until' => 'datetime', 'last_message_at' => 'datetime', 'last_alert_at' => 'datetime', 'support_asked_at' => 'datetime',
        ];
    }

    /** The support ticket the owner made from this conversation, if any. */
    public function supportTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'support_ticket_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(DeskMessage::class);
    }
}
