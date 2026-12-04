<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A project or stream of work inside a space. */
class TeamList extends Model
{
    protected $fillable = ['team_space_id', 'name', 'description', 'color', 'owner_id', 'due_date', 'created_by_id', 'archived_at'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'due_date' => 'date:Y-m-d'];
    }

    public function space(): BelongsTo
    {
        return $this->belongsTo(TeamSpace::class, 'team_space_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(TeamTask::class);
    }
}
