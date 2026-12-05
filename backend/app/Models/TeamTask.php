<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One piece of internal work, or (with a parent) one smaller step of it. */
class TeamTask extends Model
{
    use SoftDeletes;

    public const STATUSES = ['todo' => 'To do', 'in_progress' => 'In progress', 'in_review' => 'In review', 'blocked' => 'Blocked', 'done' => 'Done'];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    public const REPEATS = ['daily' => 'Every working day', 'weekly' => 'Every week', 'two_weeks' => 'Every two weeks', 'monthly' => 'Every month'];

    /** Progress of a task without subtasks. */
    private const STATUS_PROGRESS = ['todo' => 0, 'in_progress' => 40, 'blocked' => 40, 'in_review' => 80, 'done' => 100];

    protected $fillable = [
        'team_list_id', 'parent_id', 'title', 'description', 'team_kind_id', 'status', 'priority', 'start_date',
        'due_date', 'estimate_hours', 'blocked_reason', 'created_by_id', 'completed_at', 'reviewer_id', 'acceptance_criteria', 'required_skills',
        'repeat_every', 'repeat_day', 'team_status_id', 'team_sprint_id', 'team_goal_id',
    ];

    protected $attributes = ['status' => 'todo', 'priority' => 'normal'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'estimate_hours' => 'float', 'completed_at' => 'datetime', 'reviewer_id' => 'integer', 'required_skills' => 'array'];
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(TeamList::class, 'team_list_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    public function kind(): BelongsTo
    {
        return $this->belongsTo(TeamKind::class, 'team_kind_id');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_task_assignees')->withPivot('role')->withTimestamps()->orderBy('name');
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(TeamTag::class, 'team_task_tags')->orderBy('name');
    }

    public function checklist(): HasMany
    {
        return $this->hasMany(TeamChecklistItem::class)->orderBy('id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TeamComment::class)->orderBy('id');
    }

    public function files(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(TeamStatus::class, 'team_status_id');
    }

    public function fieldValues(): HasMany
    {
        return $this->hasMany(TeamFieldValue::class);
    }

    /** The tasks that have to be finished before this one. */
    public function waitsFor(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'team_dependencies', 'team_task_id', 'waits_for_id')->orderBy('team_tasks.id');
    }

    /** The tasks waiting for this one. */
    public function holds(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'team_dependencies', 'waits_for_id', 'team_task_id')->orderBy('team_tasks.id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TeamTaskEvent::class)->orderByDesc('id');
    }

    /** Percent done: from the subtasks when there are any, otherwise from the status. A finished task is 100. */
    public function progress(): int
    {
        if ($this->status === 'done' || $this->subtasks->isEmpty()) {
            return self::STATUS_PROGRESS[$this->status] ?? 0;
        }

        return (int) floor($this->subtasks->where('status', 'done')->count() / $this->subtasks->count() * 100);
    }
}
