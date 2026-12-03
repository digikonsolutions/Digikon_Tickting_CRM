<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamFieldValue extends Model
{
    public $timestamps = false;

    protected $fillable = ['team_task_id', 'team_field_id', 'value'];

    public function field(): BelongsTo
    {
        return $this->belongsTo(TeamField::class, 'team_field_id');
    }
}
