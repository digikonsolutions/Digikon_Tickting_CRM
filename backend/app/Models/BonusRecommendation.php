<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of the employee performance reviews (config/performance.php). */
class BonusRecommendation extends Model
{
    protected $table = 'bonus_recommendations';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['reasons' => 'array', 'decided_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
