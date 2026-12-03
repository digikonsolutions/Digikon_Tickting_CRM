<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of the employee performance reviews (config/performance.php). */
class EmployeePerformancePeriod extends Model
{
    protected $table = 'employee_performance_periods';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['parts' => 'array', 'computed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
