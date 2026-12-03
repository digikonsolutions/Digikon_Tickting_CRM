<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class TimeEntry extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'ticket_id', 'work_item_id', 'team_task_id', 'user_id', 'entry_date', 'minutes', 'started_at', 'ended_at',
        'note', 'source', 'auto_stopped', 'stop_reason', 'modified_reason',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'minutes' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'auto_stopped' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Logged time uses up the agency's monthly plan hours; the plan ends the moment they are gone.
        static::saved(function (TimeEntry $entry): void {
            if ($entry->minutes === null) {
                return;
            }
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($entry): void {
                $agencyId = $entry->agencyId();
                if ($agencyId !== null) {
                    app(\App\Services\PlanHours::class)->check($agencyId);
                }
            });
        });
    }

    public function agencyId(): ?int
    {
        $id = $this->workItem()->value('agency_id') ?? $this->ticket()->value('agency_id');

        return $id === null ? null : (int) $id;
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function teamTask(): BelongsTo
    {
        return $this->belongsTo(TeamTask::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return $this->source === 'timer' && $this->minutes === null && $this->ended_at === null;
    }
}
