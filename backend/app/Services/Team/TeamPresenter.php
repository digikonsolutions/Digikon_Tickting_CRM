<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\Attachment;
use App\Models\TeamAutomation;
use App\Models\TeamField;
use App\Models\TeamChecklistItem;
use App\Models\TeamComment;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamStatus;
use App\Models\TeamTask;
use App\Models\TeamTaskEvent;
use App\Models\TeamTemplate;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TimeTracker;

/** What the team screens receive, including what the person asking may do. */
class TeamPresenter
{
    /** What a task row needs loaded. */
    public const ROW = [
        'assignees', 'reviewer', 'kind', 'tags', 'checklist', 'timeEntries', 'step', 'fieldValues', 'waitsFor',
        'subtasks.assignees', 'subtasks.reviewer', 'subtasks.kind', 'subtasks.tags', 'subtasks.checklist', 'subtasks.timeEntries', 'subtasks.step', 'subtasks.fieldValues', 'subtasks.waitsFor', 'subtasks.subtasks',
    ];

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
            'members' => $space->members->loadMissing('employeeProfile')->map(fn (User $person): array => [
                'id' => $person->id, 'name' => $person->name, 'photo_url' => $person->photoUrl(), 'headline' => $person->employeeProfile?->headline,
                'is_lead' => (bool) $person->pivot->is_lead, 'is_active' => (bool) $person->is_active,
            ])->values()->all(),
            'permissions' => [
                'manage' => $standing === 'admin',
                'create_list' => $this->access->leads($standing) && $space->archived_at === null,
                'assign_others' => $this->access->leads($standing),
                'export' => $this->access->leads($standing),
                'trash' => $this->access->leads($standing),
                'setup' => $this->access->leads($standing) && $space->archived_at === null,
            ],
        ];
    }

    /** The space's own steps, fields, templates and rules. @return array<string, mixed> */
    public function setup(TeamSpace $space): array
    {
        $of = fn (string $model) => $model::query()->where('team_space_id', $space->id)->orderBy('id')->get();

        return [
            'statuses' => $of(TeamStatus::class)->map(fn (TeamStatus $s): array => $s->only(['id', 'name', 'base', 'team_list_id']))->all(),
            'fields' => $of(TeamField::class)->map(fn (TeamField $f): array => [...$f->only(['id', 'name', 'type']), 'options' => $f->options ?? []])->all(),
            'templates' => $of(TeamTemplate::class)->map(fn (TeamTemplate $t): array => $t->only(['id', 'name']))->all(),
            'automations' => $of(TeamAutomation::class)->map(fn (TeamAutomation $a): array => $a->only(['id', 'trigger', 'action', 'action_value']))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function list(TeamList $list): array
    {
        return [
            'id' => $list->id, 'name' => $list->name, 'archived' => $list->archived_at !== null,
            'description' => $list->description, 'color' => $list->color, 'owner_id' => $list->owner_id,
            'due_date' => $list->due_date?->toDateString(),
        ];
    }

    /** Who can be named as reviewer: the department's active members and the administrators. @return list<array{id: int, name: string}> */
    public function reviewers(TeamSpace $space): array
    {
        return $space->members()->where('users.is_active', true)->get()
            ->concat(User::query()->where('role', Role::Admin->value)->where('is_active', true)->get())
            ->unique('id')->sortBy('name')->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name])->values()->all();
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
            'sprint_id' => $task->team_sprint_id,
            'goal_id' => $task->team_goal_id,
            'parent_id' => $task->parent_id,
            'title' => $task->title,
            'status' => $task->status,
            'step' => $task->step ? ['id' => $task->step->id, 'name' => $task->step->name] : null,
            'fields' => (object) $task->fieldValues->pluck('value', 'team_field_id')->all(),
            'waits_for_ids' => $task->waitsFor->pluck('id')->all(),
            'waiting_on' => $task->waitsFor->where('status', '!=', 'done')->count(),
            'priority' => $task->priority,
            'kind' => $task->kind ? ['id' => $task->kind->id, 'name' => $task->kind->name] : null,
            'start_date' => $task->start_date?->toDateString(),
            'due_date' => $task->due_date?->toDateString(),
            'estimate_hours' => $task->estimate_hours,
            'blocked_reason' => $task->blocked_reason,
            'repeat_every' => $task->repeat_every,
            'progress' => $task->progress(),
            'subtasks_total' => $task->subtasks->count(),
            'subtasks_done' => $task->subtasks->where('status', 'done')->count(),
            'assignees' => $task->assignees->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name, 'photo_url' => $person->photoUrl(), 'role' => $person->pivot->role ?? null])->values()->all(),
            'created_by_id' => $task->created_by_id,
            'reviewer' => $task->reviewer ? ['id' => $task->reviewer->id, 'name' => $task->reviewer->name] : null,
            'tags' => $task->tags->pluck('name')->values()->all(),
            'required_skills' => $task->required_skills ?? [],
            'checklist_total' => $task->checklist->count(),
            'checklist_done' => $task->checklist->where('is_done', true)->count(),
            'logged_minutes' => (int) $seen->sum('minutes'),
            'running' => $running,
            'permissions' => [
                'log_time' => $mine,
                'start_timer' => $mine && $task->status !== 'done',
                'change_status' => $this->access->canChangeStatus($viewer, $task, $standing),
                'approve' => $this->access->canApprove($viewer, $task, $standing),
                'set_reviewer' => $this->access->leads($standing),
                'edit_criteria' => $this->access->leads($standing) || $task->created_by_id === $viewer->id,
                'delete' => $this->access->canDelete($viewer, $task, $standing),
                'set_repeat' => $this->access->leads($standing) && $task->parent_id === null,
            ],
        ];
    }

    /** The task panel: the row plus description, subtasks and history. @return array<string, mixed> */
    public function detail(User $viewer, TeamTask $task, string $standing): array
    {
        $task->load([...self::ROW, 'creator', 'parent', 'list.space', 'events.user', 'timeEntries.user', 'comments.author', 'files']);
        $work = app(TeamCollaboration::class);
        $entries = $this->access->leads($standing) ? $task->timeEntries : $task->timeEntries->where('user_id', $viewer->id);

        return [
            ...$this->task($viewer, $task, $standing),
            'description' => $task->description,
            'acceptance_criteria' => $task->acceptance_criteria,
            // An administrator can review without being a member.
            'reviewer_choices' => $this->access->leads($standing) ? $this->reviewers($task->list->space) : [],
            'waits_for' => $task->waitsFor->map(fn (TeamTask $other): array => $other->only(['id', 'title', 'status']))->all(),
            'holds' => $task->holds()->get()->map(fn (TeamTask $other): array => $other->only(['id', 'title', 'status']))->all(),
            'space_id' => $task->list->team_space_id,
            'list' => $this->list($task->list),
            'parent' => $task->parent ? ['id' => $task->parent->id, 'title' => $task->parent->title] : null,
            'created_by' => $task->creator?->name,
            'created_at' => $task->created_at?->toIso8601String(),
            'subtasks' => $task->subtasks->map(fn (TeamTask $sub): array => $this->task($viewer, $sub, $standing))->all(),
            'time_entries' => $entries->whereNotNull('minutes')->sortByDesc(fn (TimeEntry $e): string => $e->entry_date->toDateString().str_pad((string) $e->id, 12, '0', STR_PAD_LEFT))
                ->map(fn (TimeEntry $e): array => $this->time->payload($e, $viewer))->values()->all(),
            'checklist' => $task->checklist->map(fn (TeamChecklistItem $item): array => ['id' => $item->id, 'title' => $item->title, 'done' => $item->is_done])->all(),
            'comments' => $task->comments->map(fn (TeamComment $comment): array => [
                'id' => $comment->id, 'body' => $comment->body, 'author' => $comment->author?->name, 'at' => $comment->created_at?->toIso8601String(),
                'can_delete' => $work->canRemoveComment($viewer, $comment, $standing),
            ])->all(),
            'files' => $task->files->map(fn (Attachment $file): array => [
                'id' => $file->id, 'name' => $file->original_name, 'size_bytes' => $file->size, 'uploaded_by' => $file->uploader_name,
                'at' => $file->created_at?->toIso8601String(), 'can_delete' => $work->canRemoveFile($viewer, $file, $standing),
            ])->all(),
            'mentionable' => $work->mentionable($task->list->space)->reject(fn (User $person): bool => $person->id === $viewer->id)->pluck('name')->values()->all(),
            'history' => $task->events->map(fn (TeamTaskEvent $event): array => [
                'id' => $event->id, 'action' => $event->action, 'changes' => $event->changes ?? [],
                'actor' => $event->user?->name, 'at' => $event->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
