<?php

namespace App\Http\Controllers\Team;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\TeamKind;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTag;
use App\Models\TeamTask;
use App\Models\User;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamPresenter;
use App\Services\Team\TeamSummary;
use App\Services\Team\TeamTaskExport;
use App\Services\Team\TeamTasks;
use App\Services\TimeTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Spaces with their members and leads, the lists inside them, and the admin's kinds of work. */
class TeamSpaceController extends Controller
{
    public function __construct(private TeamAccess $access, private TeamPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $spaces = $this->access->visibleSpaces($user)->with('members')->get();
        $open = TeamTask::query()
            ->join('team_lists', 'team_lists.id', '=', 'team_tasks.team_list_id')
            ->whereNull('team_lists.archived_at')->whereNull('team_tasks.deleted_at')->whereNull('team_tasks.parent_id')->where('team_tasks.status', '!=', 'done')
            ->groupBy('team_lists.team_space_id')
            ->pluck(DB::raw('count(*)'), 'team_lists.team_space_id');

        return response()->json([
            'spaces' => $spaces->map(fn (TeamSpace $space): array => [
                ...$this->presenter->space($space, $this->access->standing($user, $space)),
                'open_tasks' => (int) ($open[$space->id] ?? 0),
            ])->all(),
            'can_manage' => $this->access->isAdmin($user),
            'kinds' => $this->kinds(),
        ]);
    }

    /** The Team sidebar: every department the person can open, with just enough to draw the tree. No members, no tasks. */
    public function sidebar(Request $request): JsonResponse
    {
        $user = $request->user();
        $spaces = $this->access->visibleSpaces($user)->withCount('members')->orderBy('name')->get();
        $open = DB::table('team_tasks')->join('team_lists', 'team_lists.id', '=', 'team_tasks.team_list_id')
            ->whereIn('team_lists.team_space_id', $spaces->modelKeys())->whereNull('team_lists.archived_at')->whereNull('team_tasks.deleted_at')
            ->whereNull('team_tasks.parent_id')->where('team_tasks.status', '!=', 'done')->groupBy('team_lists.team_space_id')
            ->pluck(DB::raw('count(*)'), 'team_lists.team_space_id');
        $mine = DB::table('team_space_members')->where('user_id', $user->id)->pluck('team_space_id')->flip();

        return response()->json([
            'departments' => $spaces->map(fn (TeamSpace $space): array => [
                'id' => $space->id, 'name' => $space->name, 'archived' => $space->archived_at !== null,
                'members' => (int) $space->members_count, 'open_tasks' => (int) ($open[$space->id] ?? 0), 'mine' => $mine->has($space->id),
            ])->all(),
            'can_manage' => $this->access->isAdmin($user),
            'leads' => $this->access->ledSpaceIds($user) !== [],
            'inbox_unread' => $user->notifications()->where('data', 'like', '%"type":"team_task"%')->whereNull('read_at')->count(),
        ]);
    }

    /** The summary of one department: the last week, where the work stands, who carries it, what happened. */
    public function summary(Request $request, TeamSpace $space, TeamSummary $summary): JsonResponse
    {
        $this->access->enterSpace($request->user(), $space);

        return response()->json($summary->for([$space->id]));
    }

    /** The same picture across every department the person can open, with one row per department. */
    public function analytics(Request $request, TeamSummary $summary): JsonResponse
    {
        $spaces = $this->access->visibleSpaces($request->user())->whereNull('archived_at')->orderBy('name')->get(['id', 'name']);
        $ids = $spaces->modelKeys();
        $today = now(config('app.timezone'))->toDateString();
        $rows = DB::table('team_tasks as t')->join('team_lists as l', 'l.id', '=', 't.team_list_id')->whereIn('l.team_space_id', $ids)->whereNull('l.archived_at')->whereNull('t.deleted_at')->whereNull('t.parent_id')
            ->groupBy('l.team_space_id')->selectRaw("l.team_space_id as id, sum(t.status != 'done') as open, sum(t.status = 'done') as done, sum(t.status = 'blocked') as blocked, sum(t.status != 'done' and t.due_date < ?) as overdue", [$today])->get()->keyBy('id');

        return response()->json([
            ...$summary->for($ids),
            'departments' => $spaces->map(fn (TeamSpace $s): array => [
                'id' => $s->id, 'name' => $s->name, 'open' => (int) ($rows[$s->id]->open ?? 0), 'done' => (int) ($rows[$s->id]->done ?? 0),
                'blocked' => (int) ($rows[$s->id]->blocked ?? 0), 'overdue' => (int) ($rows[$s->id]->overdue ?? 0),
            ])->sortByDesc('open')->values()->all(),
        ]);
    }

    /** The organisation as a tree: each department the person can open, its lead(s) and its members with their roles. */
    public function org(Request $request): JsonResponse
    {
        $spaces = $this->access->visibleSpaces($request->user())->whereNull('archived_at')->with(['members' => fn ($q) => $q->where('users.is_active', true)->orderBy('users.name'), 'members.employeeProfile'])->orderBy('name')->get();
        $admins = User::query()->where('role', Role::Admin)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return response()->json([
            'administrators' => $admins->map(fn (User $a): array => ['id' => $a->id, 'name' => $a->name])->all(),
            'departments' => $spaces->map(fn (TeamSpace $space): array => [
                'id' => $space->id, 'name' => $space->name, 'description' => $space->description,
                'people' => $space->members->map(fn (User $p): array => [
                    'id' => $p->id, 'name' => $p->name, 'is_lead' => (bool) $p->pivot->is_lead, 'headline' => $p->employeeProfile?->headline,
                    'discipline' => $p->employeeProfile?->department,
                ])->sortByDesc('is_lead')->values()->all(),
            ])->all(),
        ]);
    }

    /** Everyone who can be put into a space. */
    public function people(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        // Type-ahead contract: `q` matches name or email; `limit` caps the list (default 50, at most 200). The first
        // call without either keeps returning everyone, so existing screens work until they move to search.
        $query = $this->eligible()->orderBy('name');
        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like));
        }
        if ($request->has('limit')) {
            $query->limit(max(1, min(200, (int) $request->query('limit', 50))));
        }

        return response()->json([
            'people' => $query->get()->map(fn (User $person): array => [
                'id' => $person->id, 'name' => $person->name, 'role' => $person->role->value,
            ])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('team_spaces', 'name')], ...$this->spaceRules()]);

        $space = DB::transaction(function () use ($request, $data): TeamSpace {
            $space = TeamSpace::create(['name' => $data['name'], 'description' => $data['description'] ?? null, 'created_by_id' => $request->user()->id]);
            $this->setMembers($request->user(), $space, $data['members'] ?? []);

            return $space;
        });

        return response()->json(['space' => $this->presenter->space($space->load('members'), 'admin')], 201);
    }

    public function update(Request $request, TeamSpace $space): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('team_spaces', 'name')->ignore($space->id)],
            'archived' => ['sometimes', 'boolean'],
            ...$this->spaceRules(),
        ]);

        DB::transaction(function () use ($request, $space, $data): void {
            $space->fill(collect($data)->only(['name', 'description'])->all());
            if (array_key_exists('archived', $data)) {
                $space->archived_at = $data['archived'] ? ($space->archived_at ?? now()) : null;
            }
            $space->save();
            if ($space->archived_at !== null) {
                app(TimeTracker::class)->stopForTeamTasks($space->tasks()->pluck('team_tasks.id'), 'task_archived');
            }
            if (array_key_exists('members', $data)) {
                $this->setMembers($request->user(), $space, $data['members'] ?? [], $data['hand_over_to'] ?? null);
            }
        });

        return response()->json(['space' => $this->presenter->space($space->load('members'), 'admin')]);
    }

    public function export(Request $request, TeamSpace $space, TeamTaskExport $export): StreamedResponse
    {
        $standing = $this->access->enterSpace($request->user(), $space);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can export the tasks.');

        return $export->download($space, $standing);
    }

    /** One space with its lists and tasks. */
    public function show(Request $request, TeamSpace $space): JsonResponse
    {
        $user = $request->user();
        $standing = $this->access->enterSpace($user, $space);
        $lists = $space->lists()->when($standing !== 'admin', fn ($q) => $q->whereNull('archived_at'))->get();
        $query = TeamTask::query()
            ->whereIn('team_list_id', $lists->whereNull('archived_at')->pluck('id'))
            ->whereNull('parent_id');
        // Paging contract for big departments: `limit` (1-200) returns that many tasks, newest first; pass the returned
        // `next_cursor` as `cursor` for the following page. Without `limit` every task comes back, as before.
        $paged = $request->has('limit');
        $total = $paged ? (clone $query)->count() : null;
        $limit = $paged ? max(1, min(200, (int) $request->query('limit'))) : null;
        if ($paged) {
            $query->when($request->filled('cursor'), fn ($q) => $q->where('id', '<', (int) $request->query('cursor')))->limit($limit + 1);
        }
        $tasks = $query->with(TeamPresenter::ROW)->orderByDesc('id')->get();
        $more = $paged && $tasks->count() > $limit;
        if ($more) {
            $tasks = $tasks->take($limit)->values();
        }

        return response()->json([
            ...($paged ? ['tasks_total' => $total, 'next_cursor' => $more ? $tasks->last()->id : null] : []),
            'space' => [...$this->presenter->space($space->load('members'), $standing), 'assignable_ids' => $this->access->assignableIds($user, $space, $standing)],
            'lists' => $lists->map(fn (TeamList $list): array => $this->presenter->list($list))->all(),
            'tasks' => $tasks->map(fn (TeamTask $task): array => [
                ...$this->presenter->task($user, $task, $standing),
                'subtasks' => $task->subtasks->map(fn (TeamTask $sub): array => $this->presenter->task($user, $sub, $standing))->all(),
            ])->all(),
            'kinds' => $this->kinds(),
            'setup' => $this->presenter->setup($space),
            // Tags that only a deleted task carries stay for its restore, but are not offered.
            'tags' => TeamTag::query()->where('team_space_id', $space->id)
                ->whereIn('id', DB::table('team_task_tags')->join('team_tasks', 'team_tasks.id', '=', 'team_task_tags.team_task_id')->whereNull('team_tasks.deleted_at')->select('team_task_tags.team_tag_id'))
                ->orderBy('name')->pluck('name')->all(),
        ]);
    }

    /**
     * Who belongs to a department, in what part, and how their work here is going. Everyone in the department sees the
     * roster and the task counts; a lead and the administrator also see planned hours against capacity, and only the
     * administrator sees whether each person is at work today (attendance is theirs alone).
     */
    public function roster(Request $request, TeamSpace $space): JsonResponse
    {
        $standing = $this->access->enterSpace($request->user(), $space);
        $leads = $this->access->leads($standing);
        $admin = $standing === 'admin';
        $members = $space->members()->with('employeeProfile')->orderBy('users.name')->get();
        $ids = $members->modelKeys();
        $today = now(config('app.timezone'))->toDateString();
        $since = now(config('app.timezone'))->subDays(30)->toDateString();

        $open = DB::table('team_task_assignees as a')->join('team_tasks as t', 't.id', '=', 'a.team_task_id')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->where('l.team_space_id', $space->id)->whereIn('a.user_id', $ids)->whereNull('t.deleted_at')->whereNull('t.parent_id')
            ->groupBy('a.user_id')->selectRaw(
                "a.user_id,
                 sum(t.status != 'done' and l.archived_at is null) as open_tasks,
                 sum(t.status != 'done' and l.archived_at is null and t.due_date is not null and t.due_date < ?) as overdue,
                 sum(t.status = 'done' and t.completed_at >= ?) as done_30,
                 sum(case when t.status != 'done' and l.archived_at is null then coalesce(t.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = t.id) else 0 end) as hours",
                [$today, $since],
            )->get()->keyBy('user_id');
        $elsewhere = DB::table('team_space_members')->join('team_spaces', 'team_spaces.id', '=', 'team_space_members.team_space_id')
            ->whereIn('user_id', $ids)->where('team_space_id', '!=', $space->id)->whereNull('team_spaces.archived_at')->groupBy('user_id')->pluck(DB::raw('count(*)'), 'user_id');
        $attendance = $admin ? DB::table('attendance_records')->whereIn('user_id', $ids)->where('work_date', $today)->pluck('status', 'user_id') : collect();

        $capacities = $leads ? app(\App\Services\Team\TeamCapacity::class)->for($ids) : [];

        return response()->json([
            'space' => ['id' => $space->id, 'name' => $space->name],
            'can_see_load' => $leads, 'can_see_attendance' => $admin, 'today' => $today,
            'people' => $members->map(function (User $person) use ($open, $elsewhere, $attendance, $leads, $admin, $capacities): array {
                $row = $open[$person->id] ?? null;
                $profile = $person->employeeProfile;
                $capacity = $capacities[$person->id]['capacity'] ?? 0.0;
                $hours = round((float) ($row->hours ?? 0), 1);
                // The administrator is the owner, not staff: no load against a working week and no attendance.
                $staff = $person->role !== Role::Admin;

                return [
                    'id' => $person->id, 'name' => $person->name, 'email' => $person->email, 'photo_url' => $person->photoUrl(), 'is_active' => (bool) $person->is_active,
                    'role' => $person->role === Role::Admin ? 'admin' : ($person->pivot->is_lead ? 'lead' : 'member'),
                    'headline' => $profile?->headline, 'discipline' => $profile?->department,
                    'open_tasks' => (int) ($row->open_tasks ?? 0), 'overdue' => (int) ($row->overdue ?? 0), 'done_30' => (int) ($row->done_30 ?? 0),
                    'other_departments' => (int) ($elsewhere[$person->id] ?? 0),
                    ...($leads && $staff ? ['estimated_hours' => $hours, 'capacity_hours' => $capacity, 'days_off' => $capacities[$person->id]['days_off'], 'load' => $capacity > 0 ? (int) round($hours / $capacity * 100) : null] : []),
                    ...($admin && $staff ? ['attendance_today' => $attendance[$person->id] ?? null] : []),
                ];
            })->values()->all(),
        ]);
    }

    /** The department's lists with their open-task counts: what the sidebar shows under a department when it opens. */
    public function listsOf(Request $request, TeamSpace $space): JsonResponse
    {
        $this->access->enterSpace($request->user(), $space);
        $open = DB::table('team_tasks')->whereNull('deleted_at')->whereNull('parent_id')->where('status', '!=', 'done')->groupBy('team_list_id')->pluck(DB::raw('count(*)'), 'team_list_id');

        return response()->json(['lists' => $space->lists()->whereNull('archived_at')->orderBy('name')->get()
            ->map(fn (TeamList $list): array => ['id' => $list->id, 'name' => $list->name, 'color' => $list->color, 'open_tasks' => (int) ($open[$list->id] ?? 0)])->all()]);
    }

    public function storeList(Request $request, TeamSpace $space): JsonResponse
    {
        $standing = $this->access->enterSpace($request->user(), $space);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the administrator can create lists.');
        abort_if($space->archived_at !== null, 422, 'This is archived. Restore it before changing it.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('team_lists', 'name')->where('team_space_id', $space->id)],
            ...$this->listDetails($space->id),
        ]);
        $list = $space->lists()->create([...Arr::only($data, ['name', 'description', 'color', 'owner_id', 'due_date']), 'created_by_id' => $request->user()->id]);

        return response()->json(['list' => $this->presenter->list($list)], 201);
    }

    /** The optional details of a list; its owner has to belong to the department. @return array<string, mixed> */
    private function listDetails(int $spaceId): array
    {
        return [
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'owner_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_space_members', 'user_id')->where('team_space_id', $spaceId)],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function updateList(Request $request, TeamList $list): JsonResponse
    {
        $standing = $this->access->enterList($request->user(), $list);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the administrator can change lists.');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('team_lists', 'name')->where('team_space_id', $list->team_space_id)->ignore($list->id)],
            'archived' => ['sometimes', 'boolean'],
            ...$this->listDetails($list->team_space_id),
        ]);
        if (array_key_exists('archived', $data)) {
            abort_unless($standing === 'admin', 403, 'Only the administrator can archive or restore a list.');
            $list->archived_at = $data['archived'] ? ($list->archived_at ?? now()) : null;
        }
        $list->fill(Arr::only($data, ['name', 'description', 'color', 'owner_id', 'due_date']))->save();
        if ($list->archived_at !== null) {
            app(TimeTracker::class)->stopForTeamTasks($list->tasks()->pluck('id'), 'task_archived');
        }

        return response()->json(['list' => $this->presenter->list($list)]);
    }

    public function storeKind(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:40', Rule::unique('team_kinds', 'name')]]);
        TeamKind::create($data);

        return response()->json(['kinds' => $this->kinds()], 201);
    }

    public function updateKind(Request $request, TeamKind $kind): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:40', Rule::unique('team_kinds', 'name')->ignore($kind->id)]]);
        $kind->update($data);

        return response()->json(['kinds' => $this->kinds()]);
    }

    /** Tasks that carried the label simply lose it. */
    public function destroyKind(Request $request, TeamKind $kind): JsonResponse
    {
        $this->requireAdmin($request);
        $kind->delete();

        return response()->json(['kinds' => $this->kinds()]);
    }

    private function requireAdmin(Request $request): void
    {
        abort_unless($this->access->isAdmin($request->user()), 403, 'Only the administrator can do this.');
    }

    private function eligible()
    {
        return User::query()->whereIn('role', [Role::Admin->value, Role::Employee->value])->where('is_active', true);
    }

    /** @return array<string, mixed> */
    private function spaceRules(): array
    {
        return [
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'members' => ['sometimes', 'nullable', 'array', 'max:200'],
            'members.*.user_id' => ['required', 'integer', 'distinct'],
            'members.*.is_lead' => ['sometimes', 'boolean'],
            'hand_over_to' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /** Replaces the membership of a space. Internal people only; a deactivated member may stay but cannot be newly added. @param list<array{user_id: int, is_lead?: bool}> $members */
    private function setMembers(User $actor, TeamSpace $space, array $members, ?int $handOverTo = null): void
    {
        $handTo = null;
        if ($handOverTo !== null) {
            $handTo = $this->eligible()->find($handOverTo);
            if ($handTo === null || ! array_key_exists($handOverTo, collect($members)->mapWithKeys(fn (array $row): array => [(int) $row['user_id'] => true])->all())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['hand_over_to' => 'Hand the tasks to an active person who stays in this department.']);
            }
        }
        $current = $space->members()->pluck('users.id')->all();
        $wanted = collect($members)->mapWithKeys(fn (array $row): array => [(int) $row['user_id'] => ['is_lead' => (bool) ($row['is_lead'] ?? false)]])->all();
        $added = array_values(array_diff(array_keys($wanted), $current));
        if ($added !== [] && $this->eligible()->whereIn('id', $added)->count() !== count($added)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['members' => 'Only active employees and administrators can be members.']);
        }

        $space->members()->sync($wanted);
        $this->leaveTeams($space->id, array_values(array_diff($current, array_keys($wanted))));
        app(TeamTasks::class)->release($actor, $space->id, array_values(array_diff($current, array_keys($wanted))), $handTo);
    }

    /** Someone who left the department is in none of its teams, and leads none. @param list<int> $userIds */
    private function leaveTeams(int $spaceId, array $userIds): void
    {
        $teams = DB::table('team_groups')->where('team_space_id', $spaceId);
        DB::table('team_group_members')->whereIn('team_group_id', (clone $teams)->select('id'))->whereIn('user_id', $userIds)->delete();
        $teams->whereIn('lead_id', $userIds)->update(['lead_id' => null]);
    }

    /** @return list<array{id: int, name: string}> */
    private function kinds(): array
    {
        return TeamKind::query()->orderBy('id')->get()->map(fn (TeamKind $kind): array => ['id' => $kind->id, 'name' => $kind->name])->all();
    }
}
