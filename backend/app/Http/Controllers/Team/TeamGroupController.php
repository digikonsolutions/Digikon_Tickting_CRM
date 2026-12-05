<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamGroup;
use App\Models\TeamSpace;
use App\Models\User;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamCapacity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Teams inside a department. The department lead (the department's manager) or the administrator makes them; everyone in
 * the department sees who is in which. Open work and load are shown to the department lead for every team, and to a team
 * lead for their own.
 */
class TeamGroupController extends Controller
{
    public const MAX = 30;

    public function __construct(private TeamAccess $access, private TeamCapacity $capacity) {}

    public function index(Request $request, TeamSpace $space): JsonResponse
    {
        $standing = $this->access->enterSpace($request->user(), $space);

        return $this->listing($request->user(), $space, $standing);
    }

    public function store(Request $request, TeamSpace $space): JsonResponse
    {
        $standing = $this->manage($request->user(), $space);
        abort_if(TeamGroup::query()->where('team_space_id', $space->id)->count() >= self::MAX, 422, 'A department can have at most '.self::MAX.' teams.');
        $data = $request->validate($this->rules($space, null));
        $this->save(new TeamGroup(['team_space_id' => $space->id]), $data);

        return $this->listing($request->user(), $space, $standing, 201);
    }

    public function update(Request $request, TeamGroup $group): JsonResponse
    {
        $standing = $this->manage($request->user(), $group->space);
        $this->save($group, $request->validate($this->rules($group->space, $group)));

        return $this->listing($request->user(), $group->space, $standing);
    }

    public function destroy(Request $request, TeamGroup $group): JsonResponse
    {
        $standing = $this->manage($request->user(), $group->space);
        $space = $group->space;
        $group->delete();

        return $this->listing($request->user(), $space, $standing);
    }

    private function manage(User $user, TeamSpace $space): string
    {
        $standing = $this->access->enterSpace($user, $space);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the administrator sets up teams.');
        abort_if($space->archived_at !== null, 422, 'This is archived. Restore it before changing it.');

        return $standing;
    }

    /** @return array<string, mixed> */
    private function rules(TeamSpace $space, ?TeamGroup $group): array
    {
        $inDepartment = $space->members()->where('users.is_active', true)->pluck('users.id')->all();
        $required = $group === null ? 'required' : 'sometimes';
        $name = Rule::unique('team_groups', 'name')->where('team_space_id', $space->id);

        return [
            'name' => [$required, 'required', 'string', 'max:80', $group === null ? $name : $name->ignore($group->id)],
            'lead_id' => ['sometimes', 'nullable', 'integer', Rule::in($inDepartment)],
            'member_ids' => ['sometimes', 'array', 'max:100'],
            'member_ids.*' => ['integer', 'distinct', Rule::in($inDepartment)],
        ];
    }

    /** The team lead is always one of the team. @param array<string, mixed> $data */
    private function save(TeamGroup $group, array $data): void
    {
        DB::transaction(function () use ($group, $data): void {
            $group->fill(collect($data)->only(['name', 'lead_id'])->all())->save();
            $members = array_key_exists('member_ids', $data) ? array_map('intval', $data['member_ids']) : $group->members()->pluck('users.id')->all();
            if ($group->lead_id !== null) {
                $members[] = $group->lead_id;
            }
            $group->members()->sync(array_values(array_unique($members)));
        });
    }

    private function listing(User $viewer, TeamSpace $space, string $standing, int $code = 200): JsonResponse
    {
        $groups = TeamGroup::query()->where('team_space_id', $space->id)->with('members', 'lead')->orderBy('name')->get();
        $ids = $groups->flatMap(fn (TeamGroup $group) => $group->members->modelKeys())->unique()->values();
        $work = DB::table('team_task_assignees as a')->join('team_tasks as t', 't.id', '=', 'a.team_task_id')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->where('l.team_space_id', $space->id)->whereIn('a.user_id', $ids)->whereNull('t.deleted_at')->whereNull('t.parent_id')->whereNull('l.archived_at')->where('t.status', '!=', 'done')
            ->groupBy('a.user_id')
            ->selectRaw('a.user_id, count(*) as open_tasks, sum(t.status = ?) as in_review, sum(coalesce(t.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = t.id)) as hours', ['in_review'])
            ->get()->keyBy('user_id');
        $capacity = $this->capacity->for($ids);
        $manages = $this->access->leads($standing);

        return response()->json([
            'can_manage' => $manages && $space->archived_at === null,
            'teams' => $groups->map(function (TeamGroup $group) use ($viewer, $manages, $work, $capacity): array {
                $sees = $manages || $group->lead_id === $viewer->id;

                return [
                    'id' => $group->id, 'name' => $group->name,
                    'lead' => $group->lead ? ['id' => $group->lead->id, 'name' => $group->lead->name] : null,
                    'sees_load' => $sees,
                    'members' => $group->members->map(function (User $person) use ($sees, $work, $capacity): array {
                        $hours = round((float) ($work[$person->id]->hours ?? 0), 1);
                        $can = $capacity[$person->id];

                        return [
                            'id' => $person->id, 'name' => $person->name,
                            ...($sees ? [
                                'open_tasks' => (int) ($work[$person->id]->open_tasks ?? 0), 'in_review' => (int) ($work[$person->id]->in_review ?? 0),
                                'estimated_hours' => $hours, 'capacity_hours' => $can['capacity'], 'days_off' => $can['days_off'],
                                'load' => $can['capacity'] > 0 ? (int) round($hours / $can['capacity'] * 100) : null,
                            ] : []),
                        ];
                    })->values()->all(),
                ];
            })->all(),
        ], $code);
    }
}
