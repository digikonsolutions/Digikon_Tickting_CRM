<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One typed message in the Ask panel, the answer it got and, if given, the person's thumbs up or down. */
class AssistantTurn extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['understood' => 'boolean', 'used_ai' => 'boolean', 'rated_at' => 'datetime'];
    }
}
