<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\TeamTaskEvent;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TimeTracker;

/** What the team screens receive, including what the person asking may do. */
class TeamPresenter
{
    /** What a task row needs loaded. */
    public const ROW = ['assignees', 'kind', 'timeEntries', 'subtasks.assignees', 'subtasks.kind', 'subtasks.timeEntries', 'subtasks.subtasks'];

    public function __construct(private TeamAccess $access, private TimeTracker $time) {}

    /** @return array<string, mixed> */
    public function space(TeamSpace $space, string $standing): array
    {
        return [
            'id' => $space->id,
            'name' => $space->name,
            'description' => $space->description,
            'archived' => $space->archived_at !== null,
            'standing' => $standing,
            'members' => $space->members->map(fn (User $person): array => [
                'id' => $person->id, 'name' => $person->name, 'photo_url' => $person->photoUrl(),
                'is_lead' => (bool) $person->pivot->is_lead, 'is_active' => (bool) $person->is_active,
            ])->values()->all(),
            'permissions' => [
                'manage' => $standing === 'admin',
                'create_list' => $this->access->leads($standing) && $space->archived_at === null,
                'assign_others' => $this->access->leads($standing),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function list(TeamList $list): array
    {
        return ['id' => $list->id, 'name' => $list->name, 'archived' => $list->archived_at !== null];
    }

    /** One task row. Needs self::ROW loaded. @return array<string, mixed> */
    public function task(User $viewer, TeamTask $task, string $standing): array
    {
        // Only an employee on the task logs time. The lead and the admin see everyone's, others only their own.
        $mine = $viewer->role === Role::Employee && $task->assignees->contains('id', $viewer->id);
        $seen = $this->access->leads($standing) ? $task->timeEntries : $task->timeEntries->where('user_id', $viewer->id);
        $running = $viewer->role === Role::Employee && $this->time->runningFor($viewer)?->team_task_id === $task->id;

        return [
            'id' => $task->id,
            'list_id' => $task->team_list_id,
            'parent_id' => $task->parent_id,
            'title' => $task->title,
            'status' => $task->status,
            'priority' => $task->priority,
            'kind' => $task->kind ? ['id' => $task->kind->id, 'name' => $task->kind->name] : null,
            'start_date' => $task->start_date?->toDateString(),
            'due_date' => $task->due_date?->toDateString(),
            'estimate_hours' => $task->estimate_hours,
            'blocked_reason' => $task->blocked_reason,
            'progress' => $task->progress(),
            'subtasks_total' => $task->subtasks->count(),
            'subtasks_done' => $task->subtasks->where('status', 'done')->count(),
            'assignees' => $task->assignees->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name, 'photo_url' => $person->photoUrl()])->values()->all(),
            'created_by_id' => $task->created_by_id,
            'logged_minutes' => (int) $seen->sum('minutes'),
            'running' => $running,
            'permissions' => [
                'log_time' => $mine,
                'start_timer' => $mine && $task->status !== 'done',
                'change_status' => $this->access->canChangeStatus($viewer, $task, $standing),
                'delete' => $this->access->canDelete($viewer, $task, $standing),
            ],
        ];
    }

    /** The task panel: the row plus description, subtasks and history. @return array<string, mixed> */
    public function detail(User $viewer, TeamTask $task, string $standing): array
    {
        $task->load([...self::ROW, 'creator', 'parent', 'list.space', 'events.user', 'timeEntries.user']);
        $entries = $this->access->leads($standing) ? $task->timeEntries : $task->timeEntries->where('user_id', $viewer->id);

        return [
            ...$this->task($viewer, $task, $standing),
            'description' => $task->description,
            'space_id' => $task->list->team_space_id,
            'list' => $this->list($task->list),
            'parent' => $task->parent ? ['id' => $task->parent->id, 'title' => $task->parent->title] : null,
            'created_by' => $task->creator?->name,
            'created_at' => $task->created_at?->toIso8601String(),
            'subtasks' => $task->subtasks->map(fn (TeamTask $sub): array => $this->task($viewer, $sub, $standing))->all(),
            'time_entries' => $entries->whereNotNull('minutes')->sortByDesc(fn (TimeEntry $e): string => $e->entry_date->toDateString().str_pad((string) $e->id, 12, '0', STR_PAD_LEFT))
                ->map(fn (TimeEntry $e): array => $this->time->payload($e, $viewer))->values()->all(),
            'history' => $task->events->map(fn (TeamTaskEvent $event): array => [
                'id' => $event->id, 'action' => $event->action, 'changes' => $event->changes ?? [],
                'actor' => $event->user?->name, 'at' => $event->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
