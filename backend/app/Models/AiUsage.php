<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One call made to the AI helper (see App\Services\Ai\AiBudget). */
class AiUsage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['reply' => 'array', 'cost_usd' => 'float', 'input_tokens' => 'integer', 'output_tokens' => 'integer'];
    }
}
