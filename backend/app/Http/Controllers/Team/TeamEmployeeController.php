<?php

namespace App\Http\Controllers\Team;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\TeamSpace;
use App\Models\User;
use App\Services\Team\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Employees directory of the Team area: one page of people at a time, searchable and filterable, so it stays fast
 * at a thousand people. The administrator sees everyone; a department lead sees the people of the departments they lead.
 */
class TeamEmployeeController extends Controller
{
    public const MAX_PER_PAGE = 100;

    public function __construct(private TeamAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $led = $this->access->ledSpaceIds($viewer);
        abort_if($led === [], 403, 'Only department leads and the administrator see the employees.');
        $admin = $this->access->isAdmin($viewer);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'department' => ['nullable', 'integer'],
            'discipline' => ['nullable', 'string', 'in:'.implode(',', EmployeeProfile::DEPARTMENTS)],
            'role' => ['nullable', 'in:admin,lead,member'],
            'sort' => ['nullable', 'in:name,open'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $query = User::query()->whereIn('role', [Role::Admin->value, Role::Employee->value])->where('is_active', true);
        if (! $admin) {
            $query->whereIn('id', DB::table('team_space_members')->whereIn('team_space_id', $led)->select('user_id'));
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhereIn('id', DB::table('employee_profiles')->where('employee_code', 'like', $like)->select('user_id')));
        }
        if (! empty($data['department'])) {
            abort_unless(in_array((int) $data['department'], $led, true), 404);
            $query->whereIn('id', DB::table('team_space_members')->where('team_space_id', $data['department'])->select('user_id'));
        }
        if (! empty($data['discipline'])) {
            $query->whereIn('id', DB::table('employee_profiles')->where('department', $data['discipline'])->select('user_id'));
        }
        $leaders = DB::table('team_space_members')->where('is_lead', true)->select('user_id');
        match ($data['role'] ?? null) {
            'admin' => $query->where('role', Role::Admin->value),
            'lead' => $query->where('role', '!=', Role::Admin->value)->whereIn('id', $leaders),
            'member' => $query->where('role', '!=', Role::Admin->value)->whereNotIn('id', $leaders),
            default => null,
        };

        if (($data['sort'] ?? 'name') === 'open') {
            // Most open work first, counted the way the table counts it: tasks, not subtasks, in departments in use.
            $query->orderByRaw('(select count(*) from team_task_assignees a join team_tasks t on t.id = a.team_task_id join team_lists l on l.id = t.team_list_id
                where a.user_id = users.id and t.deleted_at is null and t.parent_id is null and l.archived_at is null and t.status != ?'.($admin ? '' : ' and l.team_space_id in ('.implode(',', array_map('intval', $led)).')').') desc', ['done']);
        }
        $page = $query->orderBy('name')->orderBy('id')->paginate((int) ($data['per_page'] ?? 50), ['id', 'name', 'email', 'role'], 'page', (int) ($data['page'] ?? 1));
        $ids = $page->pluck('id')->all();

        $profiles = EmployeeProfile::query()->whereIn('user_id', $ids)->get(['user_id', 'department', 'employee_code', 'headline', 'weekly_capacity_hours', 'team_lead_id'])->keyBy('user_id');
        $reportsTo = User::query()->whereIn('id', $profiles->pluck('team_lead_id')->filter())->pluck('name', 'id');
        $memberships = DB::table('team_space_members')->join('team_spaces', 'team_spaces.id', '=', 'team_space_members.team_space_id')
            ->whereIn('team_space_members.user_id', $ids)->whereNull('team_spaces.archived_at')->when(! $admin, fn ($q) => $q->whereIn('team_spaces.id', $led))
            ->orderBy('team_spaces.name')->get(['team_space_members.user_id', 'team_space_members.is_lead', 'team_spaces.id', 'team_spaces.name'])->groupBy('user_id');
        $leading = DB::table('team_space_members')->whereIn('user_id', $ids)->where('is_lead', true)->pluck('user_id')->flip();
        $work = DB::table('team_task_assignees as a')->join('team_tasks as t', 't.id', '=', 'a.team_task_id')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->whereIn('a.user_id', $ids)->whereNull('t.deleted_at')->whereNull('t.parent_id')->whereNull('l.archived_at')->where('t.status', '!=', 'done')
            ->when(! $admin, fn ($q) => $q->whereIn('l.team_space_id', $led))->groupBy('a.user_id')
            ->selectRaw('a.user_id, count(*) as open_tasks, sum(coalesce(t.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = t.id)) as hours')
            ->get()->keyBy('user_id');

        $capacities = app(\App\Services\Team\TeamCapacity::class)->for($ids);

        return response()->json([
            'employees' => $page->map(function (User $user) use ($profiles, $reportsTo, $memberships, $leading, $work, $capacities): array {
                $profile = $profiles[$user->id] ?? null;
                $capacity = $capacities[$user->id]['capacity'];
                $hours = round((float) ($work[$user->id]->hours ?? 0), 1);
                $departments = ($memberships[$user->id] ?? collect())->map(fn ($m): array => ['id' => (int) $m->id, 'name' => $m->name, 'lead' => (bool) $m->is_lead])->values();

                return [
                    'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                    'role' => $user->role === Role::Admin ? 'admin' : ($leading->has($user->id) ? 'lead' : 'member'),
                    'code' => $profile?->employee_code, 'headline' => $profile?->headline, 'discipline' => $profile?->department,
                    'reports_to' => $profile?->team_lead_id ? ($reportsTo[$profile->team_lead_id] ?? null) : null,
                    'departments' => $departments->take(3)->all(), 'department_count' => $departments->count(),
                    'open_tasks' => (int) ($work[$user->id]->open_tasks ?? 0),
                    'estimated_hours' => $hours, 'capacity_hours' => $capacity, 'days_off' => $capacities[$user->id]['days_off'],
                    'load' => $capacity > 0 ? (int) round($hours / $capacity * 100) : null,
                ];
            })->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage()],
            'filters' => [
                'departments' => TeamSpace::query()->whereNull('archived_at')->whereIn('id', $led)->orderBy('name')->get(['id', 'name'])->map(fn ($s): array => ['id' => $s->id, 'name' => $s->name])->all(),
                'disciplines' => EmployeeProfile::DEPARTMENTS,
            ],
        ]);
    }
}
