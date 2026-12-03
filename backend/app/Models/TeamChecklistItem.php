<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line to tick off on a team task. */
class TeamChecklistItem extends Model
{
    protected $fillable = ['team_task_id', 'title', 'is_done'];

    protected $attributes = ['is_done' => false];

    protected function casts(): array
    {
        return ['is_done' => 'boolean'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(TeamTask::class, 'team_task_id');
    }
}
