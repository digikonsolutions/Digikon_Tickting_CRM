<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A smaller delivery group inside a department. Its team lead assigns and first reviews the work of its people. */
class TeamGroup extends Model
{
    protected $fillable = ['team_space_id', 'name', 'lead_id'];

    protected function casts(): array
    {
        return ['team_space_id' => 'integer', 'lead_id' => 'integer'];
    }

    public function space(): BelongsTo
    {
        return $this->belongsTo(TeamSpace::class, 'team_space_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_group_members')->withTimestamps()->orderBy('name');
    }
}
