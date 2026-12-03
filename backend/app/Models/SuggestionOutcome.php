<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What was offered for a ticket being written and what was then done (see SuggestionOutcomes). */
class SuggestionOutcome extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['project_accepted' => 'boolean', 'draft_changes' => 'array', 'decided_at' => 'datetime'];
    }
}
