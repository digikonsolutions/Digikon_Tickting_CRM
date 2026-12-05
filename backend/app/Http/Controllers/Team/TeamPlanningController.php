<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamGoal;
use App\Models\TeamSpace;
use App\Models\TeamSprint;
use App\Models\TeamTask;
use App\Services\Team\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Sprints (time boxes) and goals (what the department works towards) of one department. Leads and the administrator plan. */
class TeamPlanningController extends Controller
{
    public function __construct(private TeamAccess $access) {}

    public function index(Request $request, TeamSpace $space): JsonResponse
    {
        $standing = $this->access->enterSpace($request->user(), $space);

        return response()->json([...$this->payload($space), 'can_plan' => $this->access->leads($standing) && $space->archived_at === null]);
    }

    public function storeSprint(Request $request, TeamSpace $space): JsonResponse
    {
        $this->plan($request, $space);
        $data = $request->validate($this->sprintRules($space));
        $sprint = $space->sprints()->create([...$data, 'status' => 'planned', 'created_by_id' => $request->user()->id]);

        return response()->json(['sprint' => $this->sprintRow($sprint)], 201);
    }

    public function updateSprint(Request $request, TeamSprint $sprint): JsonResponse
    {
        $this->plan($request, $sprint->space);
        abort_if($sprint->status === 'completed', 422, 'A finished sprint can no longer be changed.');
        $data = $request->validate($this->sprintRules($sprint->space, $sprint, true));
        $sprint->fill($data);
        abort_if($sprint->end_date->lt($sprint->start_date), 422, 'The sprint cannot end before it starts.');
        $sprint->save();

        return response()->json(['sprint' => $this->sprintRow($sprint)]);
    }

    public function startSprint(Request $request, TeamSprint $sprint): JsonResponse
    {
        $this->plan($request, $sprint->space);
        abort_unless($sprint->status === 'planned', 422, 'Only a planned sprint can be started.');
        if ($sprint->space->sprints()->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['sprint' => 'Finish the running sprint before starting another.']);
        }
        $sprint->update(['status' => 'active']);

        return response()->json(['sprint' => $this->sprintRow($sprint)]);
    }

    /** Finishing keeps the done work with the sprint; what is left goes to the next sprint or back to the backlog. */
    public function completeSprint(Request $request, TeamSprint $sprint): JsonResponse
    {
        $this->plan($request, $sprint->space);
        abort_unless($sprint->status === 'active', 422, 'Only the running sprint can be finished.');
        $data = $request->validate([
            'move_to' => ['nullable', 'integer', Rule::exists('team_sprints', 'id')->where('team_space_id', $sprint->team_space_id)->whereNot('status', 'completed')->whereNot('id', $sprint->id)],
        ]);
        DB::transaction(function () use ($sprint, $data): void {
            $sprint->tasks()->where('status', '!=', 'done')->update(['team_sprint_id' => $data['move_to'] ?? null]);
            $sprint->update(['status' => 'completed', 'completed_at' => now()]);
        });

        return response()->json($this->payload($sprint->space));
    }

    public function destroySprint(Request $request, TeamSprint $sprint): JsonResponse
    {
        $this->plan($request, $sprint->space);
        $sprint->delete();

        return response()->json($this->payload($sprint->space));
    }

    public function storeGoal(Request $request, TeamSpace $space): JsonResponse
    {
        $this->plan($request, $space);
        $data = $request->validate($this->goalRules($space));
        $goal = $space->goals()->create([...$data, 'created_by_id' => $request->user()->id]);

        return response()->json(['goal' => $this->goalRow($goal->load('owner'))], 201);
    }

    public function updateGoal(Request $request, TeamGoal $goal): JsonResponse
    {
        $this->plan($request, $goal->space);
        $data = $request->validate($this->goalRules($goal->space, true) + ['status' => ['sometimes', Rule::in(TeamGoal::STATUSES)]]);
        $goal->fill($data)->save();

        return response()->json(['goal' => $this->goalRow($goal->load('owner'))]);
    }

    public function destroyGoal(Request $request, TeamGoal $goal): JsonResponse
    {
        $this->plan($request, $goal->space);
        $goal->delete();

        return response()->json($this->payload($goal->space));
    }

    /** Put a task into a sprint and/or under a goal; null takes it out. */
    public function setPlanning(Request $request, TeamTask $task): JsonResponse
    {
        $task->loadMissing('list.space');
        $space = $task->list->space;
        $this->plan($request, $space);
        abort_if($task->parent_id !== null, 422, 'A subtask goes with its task.');
        $data = $request->validate([
            'sprint_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_sprints', 'id')->where('team_space_id', $space->id)->whereNot('status', 'completed')],
            'goal_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_goals', 'id')->where('team_space_id', $space->id)],
        ]);
        if (array_key_exists('sprint_id', $data)) {
            $task->team_sprint_id = $data['sprint_id'];
        }
        if (array_key_exists('goal_id', $data)) {
            $task->team_goal_id = $data['goal_id'];
        }
        $task->save();

        return response()->json(['sprint_id' => $task->team_sprint_id, 'goal_id' => $task->team_goal_id]);
    }

    private function plan(Request $request, TeamSpace $space): void
    {
        $standing = $this->access->enterSpace($request->user(), $space);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the administrator can plan sprints and goals.');
        abort_if($space->archived_at !== null, 422, 'This is archived. Restore it before changing it.');
    }

    /** @return array<string, mixed> */
    private function sprintRules(TeamSpace $space, ?TeamSprint $sprint = null, bool $partial = false): array
    {
        $some = $partial ? ['sometimes'] : [];

        return [
            'name' => [...$some, 'required', 'string', 'max:120', Rule::unique('team_sprints', 'name')->where('team_space_id', $space->id)->ignore($sprint?->id)],
            'goal' => ['sometimes', 'nullable', 'string', 'max:500'],
            'start_date' => [...$some, 'required', 'date_format:Y-m-d'],
            'end_date' => [...$some, 'required', 'date_format:Y-m-d', ...($partial ? [] : ['after_or_equal:start_date'])],
        ];
    }

    /** @return array<string, mixed> */
    private function goalRules(TeamSpace $space, bool $partial = false): array
    {
        return [
            'title' => [...($partial ? ['sometimes'] : []), 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'owner_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_space_members', 'user_id')->where('team_space_id', $space->id)],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array{sprints: list<array<string, mixed>>, goals: list<array<string, mixed>>} */
    private function payload(TeamSpace $space): array
    {
        $counts = fn (string $column) => TeamTask::query()->whereNull('parent_id')->whereNotNull($column)
            ->whereIn($column, fn ($q) => $q->select('id')->from($column === 'team_sprint_id' ? 'team_sprints' : 'team_goals')->where('team_space_id', $space->id))
            ->groupBy($column)->selectRaw("$column as k, count(*) as total, sum(status = 'done') as done, sum(coalesce(estimate_hours, 0)) as hours")->get()->keyBy('k');
        $bySprint = $counts('team_sprint_id');
        $byGoal = $counts('team_goal_id');
        $order = ['active' => 0, 'planned' => 1, 'completed' => 2];

        return [
            'sprints' => $space->sprints()->get()
                ->sortBy(fn (TeamSprint $s): string => ($order[$s->status] ?? 3).($s->status === 'completed' ? (string) (9999999999 - $s->end_date->timestamp) : $s->start_date->toDateString()))
                ->map(fn (TeamSprint $s): array => $this->sprintRow($s, $bySprint[$s->id] ?? null))->values()->all(),
            'goals' => $space->goals()->with('owner')->orderBy('status')->orderBy('due_date')->get()
                ->map(fn (TeamGoal $g): array => $this->goalRow($g, $byGoal[$g->id] ?? null))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function sprintRow(TeamSprint $s, ?object $count = null): array
    {
        $count ??= TeamTask::query()->where('team_sprint_id', $s->id)->whereNull('parent_id')->selectRaw("count(*) as total, sum(status = 'done') as done, sum(coalesce(estimate_hours, 0)) as hours")->first();

        return [
            'id' => $s->id, 'name' => $s->name, 'goal' => $s->goal, 'status' => $s->status,
            'start_date' => $s->start_date->toDateString(), 'end_date' => $s->end_date->toDateString(),
            'completed_at' => $s->completed_at?->toIso8601String(),
            'total' => (int) ($count->total ?? 0), 'done' => (int) ($count->done ?? 0), 'hours' => round((float) ($count->hours ?? 0), 1),
        ];
    }

    /** @return array<string, mixed> */
    private function goalRow(TeamGoal $g, ?object $count = null): array
    {
        $count ??= TeamTask::query()->where('team_goal_id', $g->id)->whereNull('parent_id')->selectRaw("count(*) as total, sum(status = 'done') as done")->first();

        return [
            'id' => $g->id, 'title' => $g->title, 'description' => $g->description, 'status' => $g->status,
            'owner' => $g->owner ? ['id' => $g->owner->id, 'name' => $g->owner->name] : null,
            'due_date' => $g->due_date?->toDateString(),
            'total' => (int) ($count->total ?? 0), 'done' => (int) ($count->done ?? 0),
        ];
    }
}
