<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The admin's own list of kinds of work a task can be labelled with. */
class TeamKind extends Model
{
    protected $fillable = ['name'];
}
