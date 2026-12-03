<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A month's salary as it was calculated when the month was closed. Only the employee and administrators see it. */
class SalaryInvoice extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array', 'issued_at' => 'datetime', 'voided_at' => 'datetime', 'revision' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
