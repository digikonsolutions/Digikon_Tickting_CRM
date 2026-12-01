<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change to an employee's monthly salary. Append-only; only administrators see it. */
class SalaryChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'changed_by', 'data'];

    protected $hidden = ['data'];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array'];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
