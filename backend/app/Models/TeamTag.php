<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A label of one space's tasks. */
class TeamTag extends Model
{
    protected $fillable = ['team_space_id', 'name'];
}
