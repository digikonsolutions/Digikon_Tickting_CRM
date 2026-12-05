<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/** A department or area of the internal team (Web, Ads, Company), with its own members and department leads. */
class TeamSpace extends Model
{
    protected $fillable = ['name', 'description', 'created_by_id', 'archived_at'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_space_members')->withPivot('is_lead')->withTimestamps()->orderBy('name');
    }

    public function lists(): HasMany
    {
        return $this->hasMany(TeamList::class)->orderBy('name');
    }

    public function sprints(): HasMany
    {
        return $this->hasMany(TeamSprint::class);
    }

    public function goals(): HasMany
    {
        return $this->hasMany(TeamGoal::class);
    }

    public function tasks(): HasManyThrough
    {
        return $this->hasManyThrough(TeamTask::class, TeamList::class);
    }
}
