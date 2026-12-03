<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One typed message in the Ask panel, the answer it got and, if given, the person's thumbs up or down. */
class AssistantTurn extends Model
{
    protected $guarded = [];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function agency(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    protected function casts(): array
    {
        return ['understood' => 'boolean', 'used_ai' => 'boolean', 'rated_at' => 'datetime'];
    }
}
