<?php

namespace App\Models;

use App\Models\Concerns\StoresInAppTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One employee's attendance for one local day. */
class AttendanceRecord extends Model
{
    use StoresInAppTimezone;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'is_late' => 'boolean',
            'auto_closed' => 'boolean',
            'adjusted' => 'boolean',
            'off_day_work' => 'boolean',
            'extra_reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceBreak::class)->orderBy('started_at');
    }

    public function isOpen(): bool
    {
        return $this->check_in_at !== null && $this->check_out_at === null;
    }

    /** Time beyond the ordinary week on a finished day: all of it on a day off, otherwise the overtime. */
    public function extraMinutes(): int
    {
        return $this->check_out_at === null ? 0 : (int) ($this->off_day_work ? $this->worked_minutes : $this->overtime_minutes);
    }
}
