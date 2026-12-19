<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A login the agency shares for one ticket. */
class TicketAccessEntry extends Model
{
    protected $fillable = ['ticket_id', 'added_by', 'service', 'login', 'secret', 'url'];

    protected function casts(): array
    {
        return ['login' => 'encrypted', 'secret' => 'encrypted'];
    }
}
