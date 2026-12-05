<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** "When this happens to a task of the space, do that." */
class TeamAutomation extends Model
{
    /** "created", or a status a task is moved to. */
    public const TRIGGERS = [
        'created' => 'a task is created', 'in_progress' => 'a task moves to In progress', 'in_review' => 'a task moves to In review',
        'blocked' => 'a task is blocked', 'done' => 'a task is done',
    ];

    public const ACTIONS = ['assign' => 'assign a person', 'priority' => 'set the priority', 'tag' => 'add a tag', 'checklist' => 'add a checklist item', 'tell_leads' => 'tell the department leads'];

    protected $fillable = ['team_space_id', 'trigger', 'action', 'action_value'];
}
