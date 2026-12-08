<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamTask;
use App\Models\User;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Shift work: hand some of one person's open tasks to another person in one go. A department lead does it in the
 * departments they lead and the administrator everywhere, exactly as if they changed each task's assignees by hand,
 * so the same checks, history and notifications apply. A task the new person cannot take is skipped with the reason.
 */
class TeamShiftController extends Controller
{
    public const MAX_TASKS = 50;

    public function __construct(private TeamAccess $access, private TeamTasks $tasks) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_user_id' => ['required', 'integer', 'exists:users,id'],
            'to_user_id' => ['required', 'integer', 'exists:users,id', 'different:from_user_id'],
            'task_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_TASKS],
            'task_ids.*' => ['integer', 'distinct'],
        ]);
        $actor = $request->user();
        abort_if($this->access->ledSpaceIds($actor) === [], 403, 'Only a department lead or the administrator can shift work.');
        $from = (int) $data['from_user_id'];
        $to = User::query()->findOrFail($data['to_user_id']);

        $moved = [];
        $skipped = [];
        $tasks = TeamTask::query()->with('assignees', 'list.space')->whereIn('id', $data['task_ids'])->get()->keyBy('id');
        foreach ($data['task_ids'] as $id) {
            $task = $tasks->get($id);
            $skip = function (string $reason) use (&$skipped, $id, $task): void {
                $skipped[] = ['id' => (int) $id, 'title' => $task?->title, 'reason' => $reason];
            };
            if ($task === null) {
                $skip('This task no longer exists.');

                continue;
            }
            $standing = $this->access->standing($actor, $task->list->space);
            if ($standing === null || ! $this->access->leads($standing)) {
                $skip('You do not lead this department.');

                continue;
            }
            if ($task->list->archived_at !== null || $task->list->space->archived_at !== null || in_array($task->status, ['done', 'cancelled'], true)) {
                $skip('This task is closed or archived.');

                continue;
            }
            $before = $task->assignees->pluck('id')->map(fn ($v): int => (int) $v)->all();
            if (! in_array($from, $before, true)) {
                $skip('This task is no longer theirs.');

                continue;
            }
            $after = array_values(array_unique([...array_diff($before, [$from]), $to->id]));
            try {
                $this->tasks->update($actor, $task, $standing, ['assignee_ids' => $after]);
                $moved[] = ['id' => $task->id, 'title' => $task->title, 'estimate_hours' => $task->estimate_hours];
            } catch (ValidationException) {
                $skip("{$to->name} is not in {$task->list->space->name}.");
            } catch (HttpException $e) {
                $skip($e->getMessage() ?: 'This task could not be changed.');
            }
        }

        return response()->json([
            'moved' => $moved,
            'skipped' => $skipped,
            'hours' => round((float) collect($moved)->sum(fn (array $row): float => (float) ($row['estimate_hours'] ?? 0)), 1),
        ]);
    }
}
