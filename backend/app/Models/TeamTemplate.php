<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A task saved to start new ones from: its wording, checklist and subtasks, without people or dates. */
class TeamTemplate extends Model
{
    protected $fillable = ['team_space_id', 'name', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
