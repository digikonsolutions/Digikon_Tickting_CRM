<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One message at the away desk, from the client, the owner or the assistant. */
class DeskMessage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['extra' => 'array'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(DeskThread::class, 'desk_thread_id');
    }
}
