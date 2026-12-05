<?php

namespace App\Services\Team;

use App\Models\TeamField;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Services\Reports\CsvExport;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A space's tasks and subtasks as a spreadsheet, for the department lead and the admin. */
class TeamTaskExport
{
    private const HEADERS = [
        'Task ID', 'List', 'Task', 'Subtask of', 'Status', 'Priority', 'Kind of work', 'Assignees', 'Tags', 'Start date', 'Due date',
        'Overdue', 'Repeats', 'Estimate (hours)', 'Logged (hours)', 'Progress (%)', 'Checklist done', 'Blocked by', 'Created by', 'Created', 'Completed',
    ];

    public function download(TeamSpace $space, string $standing): StreamedResponse
    {
        // As on screen: only the admin sees lists that have been put away.
        $lists = $space->lists()->when($standing !== 'admin', fn ($q) => $q->whereNull('archived_at'))->pluck('id');
        $query = TeamTask::query()->whereIn('team_list_id', $lists);
        $truncated = (clone $query)->count() > CsvExport::MAX_ROWS;
        $tasks = $query->with(['list', 'parent', 'kind', 'creator', 'assignees', 'tags', 'checklist', 'timeEntries', 'subtasks', 'step', 'waitsFor', 'fieldValues'])
            ->orderBy('team_list_id')->orderBy('id')->limit(CsvExport::MAX_ROWS)->get();
        $today = app(TeamDashboard::class)->today()->toDateString();
        $fields = TeamField::query()->where('team_space_id', $space->id)->orderBy('id')->get();

        $rows = $tasks->map(fn (TeamTask $task): array => [
            $task->id,
            $task->list->name,
            $task->title,
            $task->parent?->title,
            TeamTask::STATUSES[$task->status] ?? $task->status,
            TeamTask::PRIORITIES[$task->priority] ?? $task->priority,
            $task->kind?->name,
            $task->assignees->pluck('name')->implode(', '),
            $task->tags->pluck('name')->implode(', '),
            $task->start_date?->toDateString(),
            $task->due_date?->toDateString(),
            $task->status !== 'done' && $task->due_date !== null && $task->due_date->toDateString() < $today,
            TeamTask::REPEATS[$task->repeat_every] ?? null,
            $task->estimate_hours,
            round($task->timeEntries->sum('minutes') / 60, 2),
            $task->progress(),
            $task->checklist->isEmpty() ? null : $task->checklist->where('is_done', true)->count().' of '.$task->checklist->count(),
            $task->blocked_reason,
            $task->creator?->name,
            $task->created_at?->toDateString(),
            $task->completed_at?->toDateString(),
            $task->step?->name,
            $task->waitsFor->pluck('title')->implode(', '),
            ...$fields->map(fn (TeamField $field): ?string => $task->fieldValues->firstWhere('team_field_id', $field->id)?->value)->all(),
        ])->all();

        return CsvExport::response("team-tasks-{$space->id}-{$today}.csv", [...self::HEADERS, 'Step', 'Waits for', ...$fields->pluck('name')->all()], $rows, $truncated);
    }
}
