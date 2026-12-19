<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One applied "Next action" on a project (see App\Services\ProjectNextAction). */
class ProjectAction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['agency_id', 'work_item_id', 'user_id', 'type', 'payload', 'undone_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
