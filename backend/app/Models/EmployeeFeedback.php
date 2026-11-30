<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Feedback about an employee: from an agency owner who held them, or from the company's administrators. */
class EmployeeFeedback extends Model
{
    protected $table = 'employee_feedback';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'ratings' => 'array', 'highlights' => 'array', 'concerns' => 'array', 'rating' => 'integer',
            'editable_until' => 'datetime', 'removed_at' => 'datetime', 'shared' => 'boolean',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    public function reply(): HasOne
    {
        return $this->hasOne(EmployeeFeedbackReply::class, 'feedback_id');
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    /** Everything from agencies, and the company feedback an administrator chose to share. */
    public function scopeReadableByEmployee($query)
    {
        return $query->where(fn ($q) => $q->where('source', 'agency')->orWhere('shared', true));
    }

    public function isEditable(): bool
    {
        return $this->status === 'published' && $this->editable_until->isFuture();
    }
}
