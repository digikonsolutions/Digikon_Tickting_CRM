<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One suggestion for who should own a support ticket, and what was then decided (see AssigneeSuggestions). */
class AssigneeSuggestion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['accepted' => 'boolean', 'decided_at' => 'datetime'];
    }
}
