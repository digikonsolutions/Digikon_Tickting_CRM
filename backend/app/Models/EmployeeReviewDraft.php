<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of the employee performance reviews (config/performance.php). */
class EmployeeReviewDraft extends Model
{
    protected $table = 'employee_review_drafts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ai_draft' => 'array', 'edited' => 'array', 'published_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
