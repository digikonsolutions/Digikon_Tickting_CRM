<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An extra field the tasks of one space carry. */
class TeamField extends Model
{
    public const TYPES = ['text' => 'Text', 'number' => 'Number', 'date' => 'Date', 'choice' => 'Choice'];

    protected $fillable = ['team_space_id', 'name', 'type', 'options'];

    protected function casts(): array
    {
        return ['options' => 'array'];
    }
}
