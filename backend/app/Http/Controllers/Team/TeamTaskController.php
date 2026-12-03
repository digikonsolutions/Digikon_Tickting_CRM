<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamList;
use App\Models\TeamTask;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamPresenter;
use App\Services\Team\TeamTasks;
use App\Services\TimeTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeamTaskController extends Controller
{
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

    /** Moves a task to a list of another space; the lead of both spaces, or the admin, decides. */
    public function move(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        $data = $request->validate(['team_list_id' => ['required', 'integer', Rule::exists('team_lists', 'id')]]);
        abort_unless($this->access->leads($standing), 403, 'Only a team lead or the admin can move a task.');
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
            // Subtasks go with their task; files have no database link, so they are removed here.
            $task->files->concat($task->subtasks->flatMap->files)->each->delete();
            $task->parent?->events()->create(['user_id' => $request->user()->id, 'action' => 'subtask_deleted', 'changes' => [['field' => 'Subtask', 'from' => $task->title]]]);
            $task->delete();
            $this->tasks->dropUnusedTags($task->list->team_space_id);
        });

        return response()->json(['deleted' => true]);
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
            'tags' => ['sometimes', 'array', 'max:10'],
            'tags.*' => ['nullable', 'string', 'max:30'],
            'team_status_id' => ['sometimes', 'nullable', 'integer'],
            'fields' => ['sometimes', 'array', 'max:20'],
        ];
    }
}
