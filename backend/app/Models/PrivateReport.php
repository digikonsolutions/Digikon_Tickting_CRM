<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An employee's confidential report to one administrator. Never include it in shared lists, activity logs or exports. */
class PrivateReport extends Model
{
    public const CATEGORIES = [
        'harassment' => 'Harassment or behaviour',
        'colleague' => 'Manager or colleague',
        'client' => 'Client behaviour',
        'pay' => 'Pay',
        'workload' => 'Workload',
        'safety' => 'Safety',
        'other' => 'Something else',
    ];

    public const STATUSES = ['new', 'reviewing', 'needs_info', 'closed'];

    protected $fillable = ['user_id', 'recipient_id', 'category', 'subject', 'hide_name', 'status'];

    protected function casts(): array
    {
        return ['subject' => 'encrypted', 'hide_name' => 'boolean'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(PrivateReportMessage::class)->orderBy('id');
    }
}
