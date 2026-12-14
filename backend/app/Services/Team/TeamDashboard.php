<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TimeTracker;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the Team tasks dashboard shows (docs/team-tasks-plan.md, section 5). A member sees their own tasks and hours;
 * a department lead also sees the people of the spaces they lead; the admin sees everything. Only team task time is ever
 * shown about other people: never their agency work, attendance or monitoring records.
 *
 * Built for 1000 people and 50 departments (docs/team-management-plan.md, section 16): totals are computed by the
 * database and only the rows a screen actually shows are loaded, never every task.
 */
class TeamDashboard
{
    public const PERIODS = ['day', 'week', 'month'];

    /** The tabs of the Tasks page and what each counts, as SQL over a top-level task. `?` stands for today. */
    public const VIEWS = [
        'open' => "status != 'done'",
        'in_review' => "status = 'in_review'",
        'blocked' => "status = 'blocked'",
        'overdue' => "status != 'done' and due_date is not null and date(due_date) < ?",
        'due_today' => "status != 'done' and due_date is not null and date(due_date) = ?",
        'unassigned' => "status != 'done' and not exists (select 1 from team_task_assignees x where x.team_task_id = team_tasks.id)",
        'done' => "status = 'done'",
        'all' => '1 = 1',
    ];

    private const PER_PAGE = 50;

    public function __construct(private TeamAccess $access, private TeamPresenter $presenter, private TeamCapacity $capacity) {}

    /** @return array<string, mixed> */
    public function overview(User $viewer, string $period, CarbonImmutable $date): array
    {
        [$spaces, $standings] = $this->spaces($viewer);
        $ids = $spaces->keys()->all();
        $led = array_values(array_intersect($this->access->ledSpaceIds($viewer), $ids));

        return [
            'today' => $this->today()->toDateString(),
            'me' => $viewer->role === Role::Employee ? $this->mine($viewer) : null,
            'sees_team' => $led !== [],
            'can_export' => $this->access->isAdmin($viewer),
            'my_tasks' => $this->myTasks($viewer, $ids, $standings),
            'quick_lists' => $this->quickLists($viewer, $spaces),
            'working_now' => $led === [] ? [] : $this->workingNow($led),
            'summary' => $led === [] ? null : [...$this->summary($ids, $led), ...$this->capacityTotals($spaces, $led)],
            'attention' => $led === [] ? ['blocked' => [], 'overdue' => []] : $this->attention($viewer, $led, $standings),
            'review' => $this->review($viewer, $ids, $led, $standings),
            'spaces_without_lead' => $this->access->isAdmin($viewer) ? $this->spacesWithoutLead($spaces) : [],
            'needs_you' => $this->access->isAdmin($viewer) ? $this->needsYou($spaces, $ids) : null,
            'progress' => $this->progress($ids),
            'departments' => $this->departments($spaces),
            'workload' => $led === [] ? [] : $this->workload($spaces, $led),
            'hours' => $this->hours($viewer, $ids, $led, $period, $date),
        ];
    }

    /**
     * One page of tasks across the departments this person can open (with `led`, only those they lead, which is what the
     * dashboard cards count). Subtasks are steps of their task and are not listed on their own.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function tasks(User $viewer, array $filters): array
    {
        [$spaces, $standings] = $this->spaces($viewer);
        $ids = $spaces->keys()->all();
        if (! empty($filters['led'])) {
            $ids = array_values(array_intersect($this->access->ledSpaceIds($viewer), $ids));
        }
        $inside = isset($filters['space']) ? array_values(array_intersect($ids, [(int) $filters['space']])) : $ids;
        $today = $this->today()->toDateString();

        $base = $this->scope($inside, true)->whereNull('parent_id');
        if (isset($filters['assignee'])) {
            $who = $filters['assignee'] === 'me' ? $viewer->id : (int) $filters['assignee'];
            $base->whereIn('id', fn ($q) => $q->select('team_task_id')->from('team_task_assignees')->where('user_id', $who));
        }
        if (isset($filters['priority'])) {
            $base->where('priority', $filters['priority']);
        }
        if (($search = trim((string) ($filters['q'] ?? ''))) !== '') {
            $base->where('title', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        $select = collect(self::VIEWS)->map(fn (string $sql, string $key): string => "sum(case when {$sql} then 1 else 0 end) as v_{$key}")->implode(', ');
        $bindings = collect(self::VIEWS)->flatMap(fn (string $sql): array => array_fill(0, substr_count($sql, '?'), $today))->all();
        $counted = (clone $base)->toBase()->selectRaw($select, $bindings)->first();
        $counts = collect(self::VIEWS)->map(fn (string $sql, string $key): int => (int) ($counted->{"v_{$key}"} ?? 0))->all();

        $view = $filters['view'] ?? 'open';
        $query = (clone $base)->whereRaw(self::VIEWS[$view], array_fill(0, substr_count(self::VIEWS[$view], '?'), $today));
        // Newest first, so a task that was just added is at the top; `sort=due` puts the most urgent date first.
        if (($filters['sort'] ?? 'newest') === 'due') {
            $query->orderByRaw('due_date is null')->orderBy('due_date');
        } elseif ($view === 'done') {
            $query->orderByDesc('completed_at');
        }
        $page = (int) ($filters['page'] ?? 1);
        $tasks = $this->withRow($query->orderByDesc('id')->forPage($page, self::PER_PAGE))->get();

        $members = fn (int $id) => $spaces[$id]->members->where('is_active', true);

        return [
            'view' => $view,
            'tasks' => $tasks->map(fn (TeamTask $t): array => $this->row($viewer, $t, $standings))->values()->all(),
            'counts' => $counts,
            'meta' => ['total' => $counts[$view], 'page' => $page, 'last_page' => max(1, (int) ceil($counts[$view] / self::PER_PAGE))],
            'departments' => $spaces->only($ids)->map(fn (TeamSpace $s): array => ['id' => $s->id, 'name' => $s->name])->values()->all(),
            'people' => collect($ids)->flatMap(fn (int $id) => $members($id))->unique('id')->sortBy('name')
                ->map(fn (User $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            // Whom this person may put on a task, for the departments on this page.
            'assignable' => (object) $tasks->map(fn (TeamTask $t): int => $t->list->team_space_id)->unique()->mapWithKeys(function (int $id) use ($viewer, $spaces, $standings, $members): array {
                $allowed = $this->access->assignableIds($viewer, $spaces[$id], $standings[$id]);

                return [$id => $members($id)->whereIn('id', $allowed)->sortBy('name')->map(fn (User $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all()];
            })->all(),
        ];
    }

    /** One member's tasks and hours, for their department lead or the admin. @return array<string, mixed> */
    public function person(User $viewer, User $person, string $period, CarbonImmutable $date): array
    {
        $led = $this->access->ledSpaceIds($viewer);
        abort_if($led === [] || ! in_array($person->role, [Role::Employee, Role::Admin], true), 404);
        [$spaces, $standings] = $this->spaces($viewer);
        $theirs = TeamSpace::query()->whereHas('members', fn ($q) => $q->where('users.id', $person->id))->pluck('id')->all();
        $shared = array_values(array_intersect($led, $spaces->keys()->all()));
        if (! $this->access->isAdmin($viewer)) {
            $shared = array_values(array_intersect($shared, $theirs));
            abort_if($shared === [], 404);
        }

        [$from, $to] = $this->range($period, $date);
        $tasks = $this->scope($shared, true)->where('status', '!=', 'done')
            ->whereIn('id', fn ($q) => $q->select('team_task_id')->from('team_task_assignees')->where('user_id', $person->id))
            ->with([...TeamPresenter::ROW, 'list.space', 'parent'])->orderBy('id')->get();
        $entries = $this->entries($this->scope($shared, false)->select('id'), $from, $to)->where('user_id', $person->id)->with('teamTask.list.space')
            ->orderByDesc('entry_date')->orderByDesc('id')->get();

        return [
            'person' => ['id' => $person->id, 'name' => $person->name, 'photo_url' => $person->photoUrl()],
            'profile' => $this->profile($person, $this->access->isAdmin($viewer) ? null : $shared),
            'progress' => $this->progressOf($person, $shared),
            'period' => $this->describe($period, $from, $to),
            'tasks' => $tasks->map(fn (TeamTask $t): array => [
                ...$this->row($viewer, $t, $standings),
                'person_minutes' => (int) $t->timeEntries->where('user_id', $person->id)->sum('minutes'),
            ])->values()->all(),
            'entries' => $entries->map(fn (TimeEntry $e): array => [
                'id' => $e->id, 'date' => $e->entry_date->toDateString(), 'minutes' => $e->minutes, 'note' => $e->note, 'source' => $e->source,
                'task' => ['id' => $e->team_task_id, 'title' => $e->teamTask->title, 'space_id' => $e->teamTask->list->team_space_id, 'space' => $e->teamTask->list->space->name],
            ])->all(),
            'total_minutes' => (int) $entries->sum('minutes'),
        ];
    }

    /**
     * Who the person is on the team: role, departments, discipline, capacity and whom they report to. Departments are
     * the ones the viewer can see (all for the administrator, the led ones for a lead).
     *
     * @param  list<int>|null  $only
     * @return array<string, mixed>
     */
    private function profile(User $person, ?array $only): array
    {
        $profile = \App\Models\EmployeeProfile::query()->where('user_id', $person->id)->first();
        $memberships = DB::table('team_space_members')->join('team_spaces', 'team_spaces.id', '=', 'team_space_members.team_space_id')
            ->where('team_space_members.user_id', $person->id)->whereNull('team_spaces.archived_at')
            ->when($only !== null, fn ($q) => $q->whereIn('team_spaces.id', $only))->orderBy('team_spaces.name')
            ->get(['team_spaces.id', 'team_spaces.name', 'team_space_members.is_lead']);
        $leads = $person->role !== Role::Admin && DB::table('team_space_members')->where('user_id', $person->id)->where('is_lead', true)->exists();
        $boss = $profile?->team_lead_id ? User::query()->find($profile->team_lead_id, ['id', 'name']) : null;

        $week = $this->capacity->for([$person->id])[$person->id];

        return [
            'email' => $person->email,
            'role' => $person->role === Role::Admin ? 'admin' : ($leads ? 'lead' : 'member'),
            'code' => $profile?->employee_code, 'headline' => $profile?->headline, 'discipline' => $profile?->department,
            'capacity_hours' => $week['weekly'], 'capacity_next_7_days' => $week['capacity'], 'days_off' => $week['days_off'], 'timezone' => $profile?->timezone, 'availability' => $profile?->availability,
            'reports_to' => $boss ? ['id' => $boss->id, 'name' => $boss->name] : null,
            'departments' => $memberships->map(fn ($m): array => ['id' => (int) $m->id, 'name' => $m->name, 'lead' => (bool) $m->is_lead])->all(),
        ];
    }

    /**
     * How a person's work has gone over the last eight weeks, in the departments the viewer can see: tasks finished per
     * week, how many were finished by their due date, and what they finished most recently. Subtasks are not counted.
     *
     * @param  list<int>  $spaceIds
     * @return array<string, mixed>
     */
    private function progressOf(User $person, array $spaceIds): array
    {
        $weeks = 8;
        $start = $this->today()->startOfWeek(CarbonImmutable::MONDAY)->subWeeks($weeks - 1);
        $done = $this->scope($spaceIds, false)->whereNull('parent_id')->where('status', 'done')->whereNotNull('completed_at')
            ->where('completed_at', '>=', $start->toDateTimeString())
            ->whereIn('id', fn ($q) => $q->select('team_task_id')->from('team_task_assignees')->where('user_id', $person->id))
            ->with('list.space')->orderByDesc('completed_at')->get();

        $perWeek = [];
        for ($i = 0; $i < $weeks; $i++) {
            $from = $start->addWeeks($i);
            $perWeek[] = [
                'week_start' => $from->toDateString(),
                'done' => $done->filter(fn (TeamTask $t): bool => $t->completed_at->toDateString() >= $from->toDateString() && $t->completed_at->toDateString() <= $from->addDays(6)->toDateString())->count(),
            ];
        }
        $dated = $done->filter(fn (TeamTask $t): bool => $t->due_date !== null);
        $onTime = $dated->filter(fn (TeamTask $t): bool => $t->completed_at->toDateString() <= $t->due_date->toDateString())->count();

        return [
            'weeks' => $perWeek,
            'done_total' => $done->count(),
            'with_due_date' => $dated->count(),
            'on_time' => $onTime,
            'on_time_rate' => $dated->count() > 0 ? (int) round($onTime / $dated->count() * 100) : null,
            'recent' => $done->take(8)->map(fn (TeamTask $t): array => [
                'id' => $t->id, 'title' => $t->title, 'space_id' => $t->list->team_space_id, 'space' => $t->list->space->name,
                'completed_at' => $t->completed_at->toDateString(), 'due_date' => $t->due_date?->toDateString(),
                'on_time' => $t->due_date === null ? null : $t->completed_at->toDateString() <= $t->due_date->toDateString(),
            ])->values()->all(),
        ];
    }

    /** Every logged entry of the period, for the admin's export. @return list<list<mixed>> */
    public function exportRows(string $period, CarbonImmutable $date): array
    {
        [$from, $to] = $this->range($period, $date);

        return TimeEntry::query()->whereNotNull('team_task_id')->whereNotNull('minutes')
            ->whereDate('entry_date', '>=', $from->toDateString())->whereDate('entry_date', '<=', $to->toDateString())
            ->with(['user', 'teamTask.list.space'])->orderBy('entry_date')->orderBy('id')
            ->limit(\App\Services\Reports\CsvExport::MAX_ROWS + 1)->get()
            ->map(fn (TimeEntry $e): array => [
                $e->entry_date->toDateString(), $e->user?->name, $e->teamTask->list->space->name, $e->teamTask->list->name,
                $e->teamTask->title, TimeTracker::hours($e->minutes), $e->teamTask->estimate_hours, $e->note,
            ])->all();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function range(string $period, CarbonImmutable $date): array
    {
        return match ($period) {
            'day' => [$date, $date],
            'month' => [$date->startOfMonth(), $date->endOfMonth()],
            default => [$date->startOfWeek(CarbonImmutable::MONDAY), $date->endOfWeek(CarbonImmutable::SUNDAY)],
        };
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }

    /** The spaces in use that this person can open, keyed by id, and their standing in each. @return array{0: Collection<int, TeamSpace>, 1: array<int, string>} */
    private function spaces(User $viewer): array
    {
        $spaces = $this->access->visibleSpaces($viewer)->whereNull('archived_at')->with('members')->get()->keyBy('id');

        return [$spaces, $spaces->map(fn (TeamSpace $s): string => $this->access->standing($viewer, $s))->all()];
    }

    /** @var array<int, list<array<string, mixed>>> */
    private array $stepsBySpace = [];

    /** A space's own steps, so a task row offers the same choices here as on the space page. @return list<array<string, mixed>> */
    private function steps(int $spaceId): array
    {
        return $this->stepsBySpace[$spaceId] ??= \App\Models\TeamStatus::query()->where('team_space_id', $spaceId)->orderBy('id')->get()
            ->map(fn (\App\Models\TeamStatus $s): array => $s->only(['id', 'name', 'base', 'team_list_id']))->all();
    }

    /**
     * The tasks of these spaces, as a query: never loaded whole. With $openOnly, lists that were archived are left out
     * (hours worked in them still happened, so hours ask for all of them).
     *
     * @param  list<int>  $spaceIds
     * @return Builder<TeamTask>
     */
    private function scope(array $spaceIds, bool $openOnly): Builder
    {
        return TeamTask::query()->whereIn('team_list_id', fn ($q) => $q->select('id')->from('team_lists')
            ->whereIn('team_space_id', $spaceIds)->when($openOnly, fn ($q) => $q->whereNull('archived_at')));
    }

    /** Tasks that still wait for someone: open lists, not subtasks, not done. @param list<int> $spaceIds @return Builder<TeamTask> */
    private function unfinished(array $spaceIds): Builder
    {
        return $this->scope($spaceIds, true)->whereNull('parent_id')->where('status', '!=', 'done');
    }

    /** @param Builder<TeamTask> $query @return Builder<TeamTask> */
    private function withRow(Builder $query): Builder
    {
        return $query->with([...TeamPresenter::ROW, 'list.space', 'parent']);
    }

    /** @param array<int, string> $standings @return array<string, mixed> */
    private function row(User $viewer, TeamTask $task, array $standings): array
    {
        return [
            ...$this->presenter->task($viewer, $task, $standings[$task->list->team_space_id]),
            'space' => ['id' => $task->list->team_space_id, 'name' => $task->list->space->name, 'steps' => $this->steps($task->list->team_space_id)],
            'list_name' => $task->list->name,
            'parent_title' => $task->parent?->title,
        ];
    }

    /** The person's own logged time, of every kind: it is the one timesheet. @return array<string, int> */
    private function mine(User $viewer): array
    {
        $today = $this->today();
        [$from, $to] = $this->range('week', $today);
        $rows = TimeEntry::query()->where('user_id', $viewer->id)->whereNotNull('minutes')
            ->whereDate('entry_date', '>=', $from->toDateString())->whereDate('entry_date', '<=', $to->toDateString())->get(['entry_date', 'minutes', 'team_task_id']);
        $todays = $rows->filter(fn (TimeEntry $e): bool => $e->entry_date->toDateString() === $today->toDateString());

        return [
            'today_minutes' => (int) $todays->sum('minutes'),
            'today_team_minutes' => (int) $todays->whereNotNull('team_task_id')->sum('minutes'),
            'week_minutes' => (int) $rows->sum('minutes'),
            'week_team_minutes' => (int) $rows->whereNotNull('team_task_id')->sum('minutes'),
        ];
    }

    /** Open tasks assigned to the person, by when they are due. @param list<int> $spaceIds @param array<int, string> $standings @return array<string, list<array<string, mixed>>> */
    private function myTasks(User $viewer, array $spaceIds, array $standings): array
    {
        $today = $this->today();
        $endOfWeek = $today->endOfWeek(CarbonImmutable::SUNDAY)->toDateString();
        $today = $today->toDateString();
        $groups = ['overdue' => [], 'today' => [], 'week' => [], 'later' => [], 'none' => []];
        $rank = array_flip(['urgent', 'high', 'normal', 'low']);

        // A person's own open work is a few dozen tasks, so this is the one place whole rows are loaded.
        $this->withRow($this->scope($spaceIds, true)->where('status', '!=', 'done')
            ->whereIn('id', fn ($q) => $q->select('team_task_id')->from('team_task_assignees')->where('user_id', $viewer->id)))
            ->get()
            ->sortBy(fn (TeamTask $t): string => ($t->due_date?->toDateString() ?? '9999-99-99').$rank[$t->priority])
            ->each(function (TeamTask $t) use (&$groups, $viewer, $standings, $today, $endOfWeek): void {
                $due = $t->due_date?->toDateString();
                $group = match (true) {
                    $due === null => 'none',
                    $due < $today => 'overdue',
                    $due === $today => 'today',
                    $due <= $endOfWeek => 'week',
                    default => 'later',
                };
                $groups[$group][] = $this->row($viewer, $t, $standings);
            });

        return $groups;
    }

    /** Where this person can add a task from the dashboard. A member of the space gets it assigned to them. @param Collection<int, TeamSpace> $spaces @return list<array<string, mixed>> */
    private function quickLists(User $viewer, Collection $spaces): array
    {
        $lists = TeamList::query()->whereIn('team_space_id', $spaces->keys())->whereNull('archived_at')->get()->groupBy('team_space_id');

        return $spaces->flatMap(fn (TeamSpace $space) => ($lists[$space->id] ?? collect())->map(fn ($list): array => [
            'id' => $list->id, 'name' => $list->name, 'space' => $space->name,
            'assigns_me' => $space->members->contains('id', $viewer->id),
        ]))->values()->all();
    }

    /** @param list<int> $led @return list<array<string, mixed>> */
    private function workingNow(array $led): array
    {
        return TimeEntry::query()->whereIn('team_task_id', $this->scope($led, false)->select('id'))->where('source', 'timer')->whereNull('ended_at')
            ->with(['user', 'teamTask.list.space'])->orderBy('started_at')->get()
            ->map(fn (TimeEntry $e): array => [
                'user' => ['id' => $e->user_id, 'name' => $e->user?->name],
                'task' => ['id' => $e->team_task_id, 'title' => $e->teamTask->title],
                'space' => ['id' => $e->teamTask->list->team_space_id, 'name' => $e->teamTask->list->space->name],
                'started_at' => $e->started_at?->toIso8601String(),
            ])->values()->all();
    }

    /** The team's state in five numbers, for the spaces this person leads. Subtasks are steps of a task, so they are not counted. @param list<int> $spaceIds @param list<int> $led @return array<string, int> */
    private function summary(array $spaceIds, array $led): array
    {
        $today = $this->today()->toDateString();
        $row = $this->unfinished($led)->toBase()->selectRaw(
            "count(*) as open, sum(status = 'in_review') as in_review, sum(status = 'blocked') as blocked, sum(due_date is not null and due_date < ?) as overdue, sum(due_date = ?) as due_today",
            [$today, $today],
        )->first();

        return [
            'open' => (int) $row->open,
            'in_review' => (int) $row->in_review,
            'blocked' => (int) $row->blocked,
            'overdue' => (int) $row->overdue,
            'due_today' => (int) $row->due_today,
            'timing_now' => TimeEntry::query()->whereIn('team_task_id', $this->scope($spaceIds, true)->select('id'))->where('source', 'timer')->whereNull('ended_at')->count(),
        ];
    }

    /** Blocked and overdue tasks of the led spaces, the oldest first. @param list<int> $led @param array<int, string> $standings @return array{blocked: list<array<string, mixed>>, overdue: list<array<string, mixed>>} */
    private function attention(User $viewer, array $led, array $standings): array
    {
        $today = $this->today()->toDateString();
        $row = fn (TeamTask $t): array => $this->row($viewer, $t, $standings);

        return [
            'blocked' => $this->withRow($this->unfinished($led)->where('status', 'blocked')->orderBy('updated_at')->limit(10))->get()->map($row)->values()->all(),
            'overdue' => $this->withRow($this->unfinished($led)->where('status', '!=', 'blocked')->whereNotNull('due_date')->whereDate('due_date', '<', $today)->orderBy('due_date')->limit(10))->get()->map($row)->values()->all(),
        ];
    }

    /** Tasks that wait for this person's decision: in review, in a space they lead or naming them as reviewer, the longest waiting first. @param list<int> $spaceIds @param list<int> $led @param array<int, string> $standings @return list<array<string, mixed>> */
    private function review(User $viewer, array $spaceIds, array $led, array $standings): array
    {
        // A team lead sees the unreviewed work of their people, in that department only.
        $teams = collect($spaceIds)->mapWithKeys(fn (int $id): array => [$id => $this->access->teamMemberIds($viewer, $id)])->filter();
        $lists = fn (array $spaces) => fn ($q) => $q->select('id')->from('team_lists')->whereIn('team_space_id', $spaces);
        $mine = function ($q) use ($viewer, $led, $teams, $lists): void {
            $q->where('reviewer_id', $viewer->id)->orWhereIn('team_list_id', $lists($led));
            foreach ($teams as $spaceId => $people) {
                $q->orWhere(fn ($w) => $w->whereNull('reviewer_id')->whereIn('team_list_id', $lists([$spaceId]))
                    ->whereIn('id', fn ($a) => $a->select('team_task_id')->from('team_task_assignees')->whereIn('user_id', $people)));
            }
        };

        return $this->withRow($this->unfinished($spaceIds)->where('status', 'in_review')->where($mine)->orderBy('updated_at')->limit(20))->get()
            ->map(fn (TeamTask $t): array => $this->row($viewer, $t, $standings))->values()->all();
    }

    /** Spaces nobody leads (or whose leads have all left), for the admin to notice. @param Collection<int, TeamSpace> $spaces @return list<array{id: int, name: string}> */
    private function spacesWithoutLead(Collection $spaces): array
    {
        return $spaces->filter(fn (TeamSpace $s): bool => $s->members->where('pivot.is_lead', true)->where('is_active', true)->isEmpty())
            ->map(fn (TeamSpace $s): array => ['id' => $s->id, 'name' => $s->name])->values()->all();
    }

    /** What only the owner can fix: empty departments, work nobody holds, people planned beyond their week. @param Collection<int, TeamSpace> $spaces @param list<int> $ids @return array<string, mixed> */
    private function needsYou(Collection $spaces, array $ids): array
    {
        $perSpace = $this->unfinished($ids)->toBase()->join('team_lists as l', 'l.id', '=', 'team_tasks.team_list_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('team_task_assignees as a')->whereColumn('a.team_task_id', 'team_tasks.id'))
            ->groupBy('l.team_space_id')->selectRaw('l.team_space_id as space_id, count(*) as n')->pluck('n', 'space_id');
        $unassigned = (int) $perSpace->sum();
        $hours = $this->unfinished($ids)->toBase()
            ->join('team_task_assignees as a', 'a.team_task_id', '=', 'team_tasks.id')->groupBy('a.user_id')
            ->selectRaw('a.user_id, sum(coalesce(team_tasks.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = team_tasks.id)) as hours')
            ->pluck('hours', 'user_id');
        $capacity = $this->capacity->for($hours->keys());
        $over = $hours->filter(fn ($h, $id): bool => (float) $h > $capacity[$id]['capacity']);
        $names = User::query()->whereIn('id', $over->keys())->where('is_active', true)->where('role', Role::Employee->value)->pluck('name', 'id');

        return [
            'empty_spaces' => $spaces->filter(fn (TeamSpace $s): bool => $s->members->where('is_active', true)->isEmpty())->map(fn (TeamSpace $s): array => ['id' => $s->id, 'name' => $s->name])->values()->all(),
            'unassigned_tasks' => $unassigned,
            'unassigned_by_space' => $perSpace->map(fn ($n, $id): array => ['id' => (int) $id, 'name' => $spaces[$id]->name ?? null, 'count' => (int) $n])->filter(fn (array $row): bool => $row['name'] !== null)->sortByDesc('count')->values()->all(),
            'overloaded' => $over->map(fn ($h, $id): array => ['id' => (int) $id, 'name' => $names[$id] ?? null, 'hours' => round((float) $h, 1), 'capacity' => $capacity[$id]['capacity'], 'days_off' => $capacity[$id]['days_off']])->filter(fn (array $row): bool => $row['name'] !== null)->sortByDesc('hours')->take(5)->values()->all(),
        ];
    }
    /** Counts per list in use. @param list<int> $spaceIds @return list<array<string, mixed>> */
    private function progress(array $spaceIds): array
    {
        $today = $this->today()->toDateString();

        return $this->scope($spaceIds, true)->whereNull('parent_id')->toBase()
            ->join('team_lists', 'team_lists.id', '=', 'team_tasks.team_list_id')
            ->join('team_spaces', 'team_spaces.id', '=', 'team_lists.team_space_id')
            ->groupBy('team_lists.id', 'team_lists.name', 'team_lists.team_space_id', 'team_spaces.name')
            ->selectRaw(
                "team_lists.id as list_id, team_lists.name as list, team_lists.team_space_id as space_id, team_spaces.name as space, count(*) as total,
                 sum(team_tasks.status = 'done') as done, sum(team_tasks.status != 'done') as open, sum(team_tasks.status = 'blocked') as blocked,
                 sum(team_tasks.status != 'done' and team_tasks.due_date is not null and team_tasks.due_date < ?) as overdue",
                [$today],
            )->get()->map(fn ($r): array => [
                'list_id' => (int) $r->list_id, 'list' => $r->list, 'space_id' => (int) $r->space_id, 'space' => $r->space,
                'total' => (int) $r->total, 'done' => (int) $r->done, 'open' => (int) $r->open, 'blocked' => (int) $r->blocked, 'overdue' => (int) $r->overdue,
            ])->sortBy(fn (array $row): string => $row['space'].' '.$row['list'])->values()->all();
    }

    /**
     * The busiest departments: open, blocked and overdue tasks, most open first. A few rows whatever the number of
     * departments, so Home stays short at fifty of them.
     *
     * @param  Collection<int, TeamSpace>  $spaces
     * @return array{total: int, top: list<array<string, mixed>>}
     */
    private function departments(Collection $spaces): array
    {
        $today = $this->today()->toDateString();
        $rows = $this->unfinished($spaces->keys()->all())->toBase()
            ->join('team_lists', 'team_lists.id', '=', 'team_tasks.team_list_id')
            ->groupBy('team_lists.team_space_id')
            ->selectRaw(
                "team_lists.team_space_id as space_id, count(*) as open, sum(team_tasks.status = 'blocked') as blocked,
                 sum(team_tasks.due_date is not null and team_tasks.due_date < ?) as overdue",
                [$today],
            )->orderByDesc('open')->limit(8)->get();

        return [
            'total' => $spaces->count(),
            'top' => $rows->map(fn ($r): array => [
                'id' => (int) $r->space_id, 'name' => $spaces[$r->space_id]->name, 'members' => $spaces[$r->space_id]->members->count(),
                'open' => (int) $r->open, 'blocked' => (int) $r->blocked, 'overdue' => (int) $r->overdue,
            ])->all(),
        ];
    }

    /**
     * The week of the people the lead looks after, in hours: what they can take on in the next seven days, what is
     * planned, the hours still free (only people with room count) and the hours planned beyond someone's week.
     *
     * @param  Collection<int, TeamSpace>  $spaces
     * @param  list<int>  $led
     * @return array{over_capacity: int, capacity_hours: float, planned_hours: float, free_hours: float, overload_hours: float}
     */
    private function capacityTotals(Collection $spaces, array $led): array
    {
        $totals = ['over_capacity' => 0, 'capacity_hours' => 0.0, 'planned_hours' => 0.0, 'free_hours' => 0.0, 'overload_hours' => 0.0];
        $people = $this->employees($spaces, $led)->pluck('id');
        if ($people->isEmpty()) {
            return $totals;
        }
        $hours = $this->unfinished($led)->toBase()
            ->join('team_task_assignees as a', 'a.team_task_id', '=', 'team_tasks.id')->whereIn('a.user_id', $people)->groupBy('a.user_id')
            ->selectRaw('a.user_id, sum(coalesce(team_tasks.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = team_tasks.id)) as hours')
            ->pluck('hours', 'user_id');
        foreach ($this->capacity->for($people) as $id => $week) {
            $planned = (float) ($hours[$id] ?? 0);
            $totals['capacity_hours'] += $week['capacity'];
            $totals['planned_hours'] += $planned;
            $totals['free_hours'] += max(0, $week['capacity'] - $planned);
            $totals['overload_hours'] += max(0, $planned - $week['capacity']);
            $totals['over_capacity'] += $planned > $week['capacity'] ? 1 : 0;
        }

        return array_map(fn ($v) => is_float($v) ? round($v, 1) : $v, $totals);
    }

    /**
     * Whose time is counted: the active employees of these departments. An administrator manages the team, so their
     * hours are not free capacity even when they are a member of a department.
     *
     * @param  Collection<int, TeamSpace>  $spaces
     * @param  list<int>  $led
     * @return Collection<int, User>
     */
    private function employees(Collection $spaces, array $led): Collection
    {
        return collect($spaces->only($led)->all())->flatMap(fn (TeamSpace $s) => $s->members->where('is_active', true)->where('role', Role::Employee))->unique('id')->values();
    }

    /** Open tasks and estimated hours per person. An estimate shared by several people is split between them. @param Collection<int, TeamSpace> $spaces @param list<int> $led @return list<array<string, mixed>> */
    private function workload(Collection $spaces, array $led): array
    {
        $people = $this->employees($spaces, $led)->sortBy('name');
        // The same tasks the summary and the progress table count: subtasks are steps of their task, not tasks of their own.
        $totals = $this->unfinished($led)->toBase()
            ->join('team_task_assignees as a', 'a.team_task_id', '=', 'team_tasks.id')
            ->whereIn('a.user_id', $people->pluck('id'))
            ->groupBy('a.user_id')
            ->selectRaw(
                'a.user_id, count(*) as open_tasks, sum(coalesce(team_tasks.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = team_tasks.id)) as hours, sum(team_tasks.estimate_hours is null) as unestimated, sum(case when date(team_tasks.due_date) = ? then 1 else 0 end) as due_today',
                [$this->today()->toDateString()],
            )->get()->keyBy('user_id');

        $capacities = $this->capacity->for($people->pluck('id'));
        // Team task time logged today (a running timer counts once it stops) and who is timing right now.
        $today = TimeEntry::query()->whereIn('team_task_id', $this->scope($led, false)->select('id'))->whereIn('user_id', $people->pluck('id'))
            ->whereNotNull('minutes')->whereDate('entry_date', $this->today()->toDateString())->groupBy('user_id')->selectRaw('user_id, sum(minutes) as minutes')->pluck('minutes', 'user_id');
        $running = collect($this->workingNow($led))->keyBy('user.id');
        // Where each person's open tasks are, so work is only suggested to someone who is in that department.
        $onLists = $this->unfinished($led)->toBase()->join('team_task_assignees as w', 'w.team_task_id', '=', 'team_tasks.id')
            ->whereIn('w.user_id', $people->pluck('id'))->select('w.user_id', 'team_tasks.team_list_id')->distinct()->get();
        $spaceOfList = DB::table('team_lists')->whereIn('id', $onLists->pluck('team_list_id')->unique())->pluck('team_space_id', 'id');
        $workIn = $onLists->groupBy('user_id')->map(fn (Collection $rows): array => $rows->map(fn ($row): int => (int) $spaceOfList[$row->team_list_id])->unique()->values()->all());
        $memberOf = fn (User $person): array => $spaces->only($led)->filter(fn (TeamSpace $s): bool => $s->members->contains('id', $person->id))->map(fn (TeamSpace $s): int => $s->id)->values()->all();

        return $people->map(fn (User $person): array => [
            'user' => ['id' => $person->id, 'name' => $person->name],
            'departments' => $memberOf($person),
            'work_in' => $workIn[$person->id] ?? [],
            'open_tasks' => (int) ($totals[$person->id]->open_tasks ?? 0),
            'estimated_hours' => round((float) ($totals[$person->id]->hours ?? 0), 2),
            'unestimated' => (int) ($totals[$person->id]->unestimated ?? 0),
            'capacity_hours' => $capacities[$person->id]['capacity'],
            'days_off' => $capacities[$person->id]['days_off'],
            'today_minutes' => (int) ($today[$person->id] ?? 0),
            // The hours they can work today, after leave and holidays (0 on a day off), and what is due today.
            'today_hours' => $capacities[$person->id]['today'],
            'due_today' => (int) ($totals[$person->id]->due_today ?? 0),
            'working_on' => isset($running[$person->id]) ? ['task' => $running[$person->id]['task'], 'space' => $running[$person->id]['space'], 'started_at' => $running[$person->id]['started_at']] : null,
        ])->values()->all();
    }

    /**
     * Logged team task time per person and per list. In a space the viewer leads, everyone's; elsewhere only their own.
     *
     * @param  list<int>  $spaceIds
     * @param  list<int>  $led
     * @return array<string, mixed>
     */
    private function hours(User $viewer, array $spaceIds, array $led, string $period, CarbonImmutable $date): array
    {
        [$from, $to] = $this->range($period, $date);
        $visible = fn ($q) => $q->where('time_entries.user_id', $viewer->id)->orWhereIn('team_lists.team_space_id', $led ?: [0]);
        $base = fn () => $this->entries($this->scope($spaceIds, false)->select('id'), $from, $to)->toBase()
            ->join('team_tasks', 'team_tasks.id', '=', 'time_entries.team_task_id')
            ->join('team_lists', 'team_lists.id', '=', 'team_tasks.team_list_id')
            ->where($visible);

        $people = $base()->groupBy('time_entries.user_id')->selectRaw('time_entries.user_id, sum(time_entries.minutes) as minutes')->get();
        $names = User::query()->whereIn('id', $people->pluck('user_id'))->pluck('name', 'id');
        $people = $people->map(fn ($r): array => ['user' => ['id' => (int) $r->user_id, 'name' => $names[$r->user_id] ?? null], 'minutes' => (int) $r->minutes])
            ->sortBy(fn (array $row): string => (string) $row['user']['name'])->values()->all();

        $perList = $base()->groupBy('team_tasks.team_list_id')->selectRaw('team_tasks.team_list_id as list_id, sum(time_entries.minutes) as minutes')->get();
        $lists = TeamList::query()->with('space')->whereIn('id', $perList->pluck('list_id'))->get()->keyBy('id');
        $listIds = $lists->keys();
        // Whole-list totals and estimates, over every period, for just the lists that appear.
        $totals = DB::table('time_entries')->join('team_tasks', 'team_tasks.id', '=', 'time_entries.team_task_id')->join('team_lists', 'team_lists.id', '=', 'team_tasks.team_list_id')
            ->whereNull('team_tasks.deleted_at')->whereIn('team_tasks.team_list_id', $listIds)->whereNotNull('time_entries.minutes')
            ->where(fn ($q) => $q->where('time_entries.user_id', $viewer->id)->orWhereIn('team_lists.team_space_id', $led ?: [0]))
            ->groupBy('team_tasks.team_list_id')->selectRaw('team_tasks.team_list_id as list_id, sum(time_entries.minutes) as minutes')->pluck('minutes', 'list_id');
        $estimates = DB::table('team_tasks')->whereNull('deleted_at')->whereIn('team_list_id', $listIds)->groupBy('team_list_id')
            ->selectRaw('team_list_id, sum(estimate_hours) as hours')->pluck('hours', 'team_list_id');

        $listRows = $perList->map(function ($r) use ($lists, $led, $totals, $estimates): array {
            $list = $lists[$r->list_id];
            $leads = in_array($list->team_space_id, $led, true);

            return [
                'list_id' => (int) $r->list_id, 'list' => $list->name, 'space' => $list->space->name,
                'minutes' => (int) $r->minutes,
                'total_minutes' => (int) ($totals[$r->list_id] ?? 0),
                // One person's hours against the whole list's estimate would mislead, so only a lead gets it.
                'estimate_hours' => $leads ? round((float) ($estimates[$r->list_id] ?? 0), 2) : null,
            ];
        })->sortBy(fn (array $row): string => $row['space'].' '.$row['list'])->values()->all();

        return [...$this->describe($period, $from, $to), 'total_minutes' => (int) array_sum(array_column($people, 'minutes')), 'people' => $people, 'lists' => $listRows];
    }

    /** @param \Illuminate\Database\Eloquent\Builder<TeamTask> $taskIds the tasks, as a query selecting their ids */
    private function entries($taskIds, CarbonImmutable $from, CarbonImmutable $to)
    {
        return TimeEntry::query()->whereIn('team_task_id', $taskIds)->whereNotNull('minutes')
            ->whereDate('entry_date', '>=', $from->toDateString())->whereDate('entry_date', '<=', $to->toDateString());
    }

    /** @return array{key: string, from: string, to: string} */
    private function describe(string $period, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return ['key' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString()];
    }
}
