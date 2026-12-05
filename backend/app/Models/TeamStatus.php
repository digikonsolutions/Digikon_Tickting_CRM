<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A space's own step inside one of the five statuses, for example "Client approval" inside In review. */
class TeamStatus extends Model
{
    protected $fillable = ['team_space_id', 'team_list_id', 'name', 'base'];
}
