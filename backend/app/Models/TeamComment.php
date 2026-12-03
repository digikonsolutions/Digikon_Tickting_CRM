<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What someone said on a team task. */
class TeamComment extends Model
{
    protected $fillable = ['team_task_id', 'user_id', 'body'];

    public function task(): BelongsTo
    {
        return $this->belongsTo(TeamTask::class, 'team_task_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
