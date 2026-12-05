<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamAssignmentCheck;
use App\Services\Team\TeamPresenter;
use App\Services\Team\TeamTasks;
use App\Services\TimeTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeamTaskController extends Controller
{
    /** How long a deleted task waits in the trash before it is gone for good. */
    public const KEEP_DAYS = 30;

    public function __construct(private TeamAccess $access, private TeamTasks $tasks, private TeamPresenter $presenter) {}

    public function store(Request $request, TeamList $list): JsonResponse
    {
        $standing = $this->access->enterList($request->user(), $list);
        $this->access->requireOpen($list);
        $data = $request->validate([...$this->rules(), 'title' => ['required', 'string', 'max:160'], 'parent_id' => ['nullable', 'integer']]);

        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = TeamTask::query()->where('team_list_id', $list->id)->find($data['parent_id']);
            abort_if($parent === null, 404);
            abort_if($parent->parent_id !== null, 422, 'A subtask cannot have subtasks of its own.');
        }

        $task = $this->tasks->create($request->user(), $list, $standing, $data, $parent);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)], 201);
    }

    /** Warnings about giving a task to these people. Only about people the asker may assign. Nothing is changed. */
    public function assignmentCheck(Request $request, TeamSpace $space, TeamAssignmentCheck $check): JsonResponse
    {
        $user = $request->user();
        $standing = $this->access->enterSpace($user, $space);
        $data = $request->validate([
            'assignee_ids' => ['required', 'array', 'max:50'],
            'assignee_ids.*' => ['integer'],
            'required_skills' => ['sometimes', 'array', 'max:10'],
            'required_skills.*' => ['nullable', 'string', 'max:60'],
            'estimate_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999'],
            'task_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $ids = array_values(array_unique(array_map('intval', $data['assignee_ids'])));
        $members = $space->members()->pluck('users.id')->all();
        $asked = array_values(array_intersect($ids, $this->access->assignableIds($user, $space, $standing), $members));
        // Work in other departments counts only where the asker oversees it.
        $spaces = array_values(array_unique([$space->id, ...$this->access->ledSpaceIds($user)]));

        return response()->json(['people' => $asked === [] ? [] : $check->for(
            $asked, TeamTasks::skills($data['required_skills'] ?? []), (float) ($data['estimate_hours'] ?? 0), $data['task_id'] ?? null, $spaces,
        )]);
    }

    public function show(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)]);
    }

    public function update(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        $data = $request->validate([...$this->rules(), 'title' => ['sometimes', 'required', 'string', 'max:160'], 'team_list_id' => ['sometimes', 'required', 'integer']]);
        $task = $this->tasks->update($request->user(), $task, $standing, $data);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)]);
    }

    /** Moves a task to a list of another department; the lead of both spaces, or the admin, decides. */
    public function move(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        $data = $request->validate(['team_list_id' => ['required', 'integer', Rule::exists('team_lists', 'id')]]);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can move a task.');
        $target = TeamList::query()->with('space')->findOrFail($data['team_list_id']);
        // A space the person cannot open does not exist for them.
        $this->access->enterList($request->user(), $target);
        $task = $this->tasks->moveToSpace($request->user(), $task, $standing, $target);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $this->access->enterTask($request->user(), $task))]);
    }

    public function destroy(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        $task->load('subtasks.timeEntries', 'timeEntries');
        abort_if($this->access->hasTime($task), 422, 'Time has been logged on this task, so it cannot be deleted.');
        abort_unless($this->access->canDelete($request->user(), $task, $standing), 403, 'You can delete only tasks you created.');

        DB::transaction(function () use ($request, $task): void {
            // The task and its subtasks go to the trash together, with their files, until a lead restores them or the trash is emptied.
            $task->parent?->events()->create(['user_id' => $request->user()->id, 'action' => 'subtask_deleted', 'changes' => [['field' => 'Subtask', 'from' => $task->title]]]);
            TeamTask::query()->whereIn('id', [$task->id, ...$task->subtasks->pluck('id')->all()])
                ->update(['deleted_at' => now(), 'deleted_by_id' => $request->user()->id]);
            $this->tasks->dropUnusedTags($task->list->team_space_id);
        });

        return response()->json(['deleted' => true]);
    }

    /** What was deleted from a space and can still come back. Only for the department lead and the admin. */
    public function trash(Request $request, TeamSpace $space): JsonResponse
    {
        $standing = $this->access->enterSpace($request->user(), $space);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can see the trash.');
        // A task, or a subtask deleted on its own; a subtask deleted with its task comes back with the task.
        $tasks = TeamTask::onlyTrashed()->whereHas('list', fn ($q) => $q->where('team_space_id', $space->id))
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereIn('parent_id', TeamTask::query()->select('id')))
            ->with('list', 'deletedBy', 'parent')->orderByDesc('deleted_at')->get();

        return response()->json(['tasks' => $tasks->map(fn (TeamTask $task): array => [
            'id' => $task->id, 'title' => $task->title, 'list' => $task->list->name, 'list_archived' => $task->list->archived_at !== null,
            'parent' => $task->parent?->title,
            'deleted_by' => $task->deletedBy?->name, 'deleted_at' => $task->deleted_at->toIso8601String(),
            'subtasks' => TeamTask::onlyTrashed()->where('parent_id', $task->id)->count(),
        ])->all(), 'keep_days' => self::KEEP_DAYS]);
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        $task = TeamTask::onlyTrashed()->with('list.space')->findOrFail($id);
        $standing = $this->access->enterTask($request->user(), $task);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can restore a task.');
        $this->access->requireOpen($task->list);
        abort_if($task->parent_id !== null && TeamTask::query()->whereKey($task->parent_id)->doesntExist(), 422, 'Restore the task this belongs to first.');

        DB::transaction(function () use ($request, $task): void {
            // Only the subtasks that went with it; one deleted earlier on its own stays deleted.
            TeamTask::onlyTrashed()->where('parent_id', $task->id)->where('deleted_at', $task->deleted_at)->restore();
            $task->restore();
            $task->forceFill(['deleted_by_id' => null])->saveQuietly();
            $task->events()->create(['user_id' => $request->user()->id, 'action' => 'restored', 'changes' => []]);
        });

        return response()->json(['task' => $this->presenter->detail($request->user(), $task->refresh(), $standing)]);
    }

    public function startTimer(Request $request, TeamTask $task, TimeTracker $time): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        $result = $time->startForTeamTask($request->user(), $task);

        return response()->json(['stopped' => $result['stopped'] !== null, 'task' => $this->presenter->detail($request->user(), $task, $standing)], 201);
    }

    public function logTime(Request $request, TeamTask $task, TimeTracker $time): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        $data = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $time->logManualForTeamTask($request->user(), $task, $data['entry_date'], (int) $data['minutes'], $data['note'] ?? null);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)], 201);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'acceptance_criteria' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'reviewer_id' => ['sometimes', 'nullable', 'integer'],
            'required_skills' => ['sometimes', 'nullable', 'array', 'max:10'],
            'required_skills.*' => ['nullable', 'string', 'max:60'],
            'team_kind_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_kinds', 'id')],
            'status' => ['sometimes', 'required', Rule::in(array_keys(TeamTask::STATUSES))],
            'priority' => ['sometimes', 'nullable', Rule::in(array_keys(TeamTask::PRIORITIES))],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'estimate_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999'],
            'blocked_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'repeat_every' => ['sometimes', 'nullable', Rule::in(array_keys(TeamTask::REPEATS))],
            'assignee_ids' => ['sometimes', 'array', 'max:50'],
            'assignee_ids.*' => ['integer'],
            'assignee_roles' => ['sometimes', 'array', 'max:50'],
            'assignee_roles.*' => ['nullable', 'string', 'max:60'],
            'tags' => ['sometimes', 'array', 'max:10'],
            'tags.*' => ['nullable', 'string', 'max:30'],
            'team_status_id' => ['sometimes', 'nullable', 'integer'],
            'fields' => ['sometimes', 'array', 'max:20'],
        ];
    }
}
