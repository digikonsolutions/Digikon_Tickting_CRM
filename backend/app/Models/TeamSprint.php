<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeamSprint extends Model
{
    public const STATUSES = ['planned', 'active', 'completed'];

    protected $fillable = ['team_space_id', 'name', 'goal', 'start_date', 'end_date', 'status', 'completed_at', 'created_by_id'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'completed_at' => 'datetime'];
    }

    public function space(): BelongsTo
    {
        return $this->belongsTo(TeamSpace::class, 'team_space_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(TeamTask::class, 'team_sprint_id');
    }
}
