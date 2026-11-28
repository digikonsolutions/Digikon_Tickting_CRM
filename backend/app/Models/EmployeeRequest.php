<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Something an employee asks the company for: one owner, a status, a conversation and files. */
class EmployeeRequest extends Model
{
    public const STATUSES = ['open', 'needs_info', 'approved', 'refused', 'done', 'cancelled'];

    public const CLOSED = ['refused', 'done', 'cancelled'];

    /** What an administrator may move a request to, from each status. */
    public const MOVES = [
        'open' => ['needs_info', 'approved', 'refused', 'done'],
        'needs_info' => ['approved', 'refused', 'done'],
        'approved' => ['done', 'refused'],
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date_from' => 'date:Y-m-d', 'date_to' => 'date:Y-m-d', 'amount' => 'float',
            'due_at' => 'datetime', 'reminded_at' => 'datetime', 'decided_at' => 'datetime',
        ];
    }

    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED, true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(EmployeeRequestMessage::class)->orderBy('id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(EmployeeRequestFile::class)->orderBy('id');
    }
}
