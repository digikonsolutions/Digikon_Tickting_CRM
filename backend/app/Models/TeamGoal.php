<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeamGoal extends Model
{
    public const STATUSES = ['active', 'achieved', 'dropped'];

    protected $fillable = ['team_space_id', 'title', 'description', 'owner_id', 'due_date', 'status', 'created_by_id'];

    protected function casts(): array
    {
        return ['due_date' => 'date'];
    }

    public function space(): BelongsTo
    {
        return $this->belongsTo(TeamSpace::class, 'team_space_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(TeamTask::class, 'team_goal_id');
    }
}
