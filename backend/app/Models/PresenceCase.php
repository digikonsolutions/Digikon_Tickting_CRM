<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A difference between computer activity and attendance on one day. A question for the employee, never a verdict. */
class PresenceCase extends Model
{
    public const OPEN = ['observed', 'reminded', 'flagged', 'explained'];

    /** What an employee can see; `observed` and `cleared` stay with administrators. */
    public const VISIBLE = ['reminded', 'flagged', 'explained', 'accepted', 'corrected', 'noticed'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'evidence' => 'array', 'first_seen_at' => 'datetime', 'flagged_at' => 'datetime', 'explained_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
