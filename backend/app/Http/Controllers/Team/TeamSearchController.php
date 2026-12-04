<?php

namespace App\Http\Controllers\Team;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\TeamSpace;
use App\Models\User;
use App\Services\Team\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The Team search box (Ctrl K): a few departments, people and tasks that match, only ones this person can open. */
class TeamSearchController extends Controller
{
    private const EACH = 6;

    public function __construct(private TeamAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $q = trim((string) $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? '');
        if (mb_strlen($q) < 2) {
            return response()->json(['departments' => [], 'people' => [], 'tasks' => []]);
        }
        $like = '%'.addcslashes($q, '%_\\').'%';
        $spaces = $this->access->visibleSpaces($viewer)->whereNull('archived_at')->pluck('id')->all();
        $led = $this->access->ledSpaceIds($viewer);

        $departments = TeamSpace::query()->whereIn('id', $spaces)->where('name', 'like', $like)->orderBy('name')->limit(self::EACH)->get(['id', 'name']);

        // People are for the administrator and for leads, and a lead only finds people of the departments they lead.
        $people = $led === [] ? collect() : User::query()->whereIn('role', [Role::Admin->value, Role::Employee->value])->where('is_active', true)
            ->when(! $this->access->isAdmin($viewer), fn ($w) => $w->whereIn('id', DB::table('team_space_members')->whereIn('team_space_id', $led)->select('user_id')))
            ->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like))->orderBy('name')->limit(self::EACH)->get(['id', 'name', 'email']);

        $tasks = DB::table('team_tasks as t')->join('team_lists as l', 'l.id', '=', 't.team_list_id')->join('team_spaces as s', 's.id', '=', 'l.team_space_id')
            ->whereIn('l.team_space_id', $spaces)->whereNull('l.archived_at')->whereNull('t.deleted_at')->where('t.title', 'like', $like)
            ->orderByDesc('t.id')->limit(self::EACH)->get(['t.id', 't.title', 't.status', 's.id as space_id', 's.name as space']);

        return response()->json([
            'departments' => $departments->map(fn ($s): array => ['id' => $s->id, 'name' => $s->name])->all(),
            'people' => $people->map(fn ($p): array => ['id' => $p->id, 'name' => $p->name, 'email' => $p->email])->all(),
            'tasks' => $tasks->map(fn ($t): array => ['id' => (int) $t->id, 'title' => $t->title, 'status' => $t->status, 'space_id' => (int) $t->space_id, 'space' => $t->space])->all(),
        ]);
    }
}
