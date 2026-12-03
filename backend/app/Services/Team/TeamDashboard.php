<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TimeTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the Team tasks dashboard shows (docs/team-tasks-plan.md, section 5). A member sees their own tasks and hours;
 * a team lead also sees the people of the spaces they lead; the admin sees everything. Only team task time is ever
 * shown about other people: never their agency work, attendance or monitoring records.
 */
class TeamDashboard
{
    public const PERIODS = ['day', 'week', 'month'];

    public function __construct(private TeamAccess $access, private TeamPresenter $presenter) {}

    /** @return array<string, mixed> */
    public function overview(User $viewer, string $period, CarbonImmutable $date): array
    {
        [$spaces, $standings] = $this->spaces($viewer);
        $led = array_values(array_intersect($this->access->ledSpaceIds($viewer), $spaces->keys()->all()));
        // Everything including archived lists: hours worked there still happened.
        $all = $this->tasks($spaces->keys()->all());
        $open = $all->filter(fn (TeamTask $task): bool => $task->list->archived_at === null);

        return [
            'today' => $this->today()->toDateString(),
            'me' => $viewer->role === Role::Employee ? $this->mine($viewer) : null,
            'sees_team' => $led !== [],
            'can_export' => $this->access->isAdmin($viewer),
            'my_tasks' => $this->myTasks($viewer, $open, $standings),
            'quick_lists' => $this->quickLists($viewer, $spaces),
            'working_now' => $led === [] ? [] : $this->workingNow($all, $led),
            'summary' => $led === [] ? null : $this->summary($open, $led),
            'attention' => $led === [] ? ['blocked' => [], 'overdue' => []] : $this->attention($viewer, $open, $led, $standings),
            'review' => $led === [] ? [] : $this->review($viewer, $open, $led, $standings),
            'spaces_without_lead' => $this->access->isAdmin($viewer) ? $this->spacesWithoutLead($spaces) : [],
            'progress' => $this->progress($open, $spaces),
            'workload' => $led === [] ? [] : $this->workload($open, $spaces, $led),
            'hours' => $this->hours($viewer, $all, $led, $period, $date),
        ];
    }

    /** One member's tasks and hours, for their team lead or the admin. @return array<string, mixed> */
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

        $all = $this->tasks($shared);
        [$from, $to] = $this->range($period, $date);
        $entries = $this->entries($all->pluck('id')->all(), $from, $to)->where('user_id', $person->id)->with('teamTask.list.space')
            ->orderByDesc('entry_date')->orderByDesc('id')->get();

        return [
            'person' => ['id' => $person->id, 'name' => $person->name, 'photo_url' => $person->photoUrl()],
            'period' => $this->describe($period, $from, $to),
            'tasks' => $all->filter(fn (TeamTask $t): bool => $t->list->archived_at === null && $t->status !== 'done' && $t->assignees->contains('id', $person->id))
                ->map(fn (TeamTask $t): array => [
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
            ->map(fn (\App\Models\TeamStatus $s): array => $s->only(['id', 'name', 'base']))->all();
    }

    /** @param list<int> $spaceIds @return Collection<int, TeamTask> */
    private function tasks(array $spaceIds): Collection
    {
        return TeamTask::query()
            ->whereHas('list', fn ($q) => $q->whereIn('team_space_id', $spaceIds))
            ->with([...TeamPresenter::ROW, 'list.space', 'parent'])->get();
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

    /** Open tasks assigned to the person, by when they are due. @param Collection<int, TeamTask> $open @param array<int, string> $standings @return array<string, list<array<string, mixed>>> */
    private function myTasks(User $viewer, Collection $open, array $standings): array
    {
        $today = $this->today();
        $endOfWeek = $today->endOfWeek(CarbonImmutable::SUNDAY)->toDateString();
        $today = $today->toDateString();
        $groups = ['overdue' => [], 'today' => [], 'week' => [], 'later' => [], 'none' => []];
        $rank = array_flip(['urgent', 'high', 'normal', 'low']);

        $open->filter(fn (TeamTask $t): bool => $t->status !== 'done' && $t->assignees->contains('id', $viewer->id))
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
        return $spaces->flatMap(fn (TeamSpace $space) => $space->lists()->whereNull('archived_at')->get()->map(fn ($list): array => [
            'id' => $list->id, 'name' => $list->name, 'space' => $space->name,
            'assigns_me' => $space->members->contains('id', $viewer->id),
        ]))->values()->all();
    }

    /** @param Collection<int, TeamTask> $all @param list<int> $led @return list<array<string, mixed>> */
    private function workingNow(Collection $all, array $led): array
    {
        $tasks = $all->filter(fn (TeamTask $t): bool => in_array($t->list->team_space_id, $led, true))->keyBy('id');

        return TimeEntry::query()->whereIn('team_task_id', $tasks->keys())->where('source', 'timer')->whereNull('ended_at')
            ->with('user')->orderBy('started_at')->get()
            ->map(fn (TimeEntry $e): array => [
                'user' => ['id' => $e->user_id, 'name' => $e->user?->name],
                'task' => ['id' => $e->team_task_id, 'title' => $tasks[$e->team_task_id]->title],
                'space' => ['id' => $tasks[$e->team_task_id]->list->team_space_id, 'name' => $tasks[$e->team_task_id]->list->space->name],
                'started_at' => $e->started_at?->toIso8601String(),
            ])->values()->all();
    }

    /** The team's state in five numbers, for the spaces this person leads. Subtasks are steps of a task, so they are not counted. @param Collection<int, TeamTask> $open @param list<int> $led @return array<string, int> */
    private function summary(Collection $open, array $led): array
    {
        $mine = $this->unfinished($open, $led);
        $today = $this->today()->toDateString();

        return [
            'open' => $mine->count(),
            'blocked' => $mine->where('status', 'blocked')->count(),
            'overdue' => $mine->filter(fn (TeamTask $t): bool => $t->due_date !== null && $t->due_date->toDateString() < $today)->count(),
            'due_today' => $mine->filter(fn (TeamTask $t): bool => $t->due_date?->toDateString() === $today)->count(),
            'timing_now' => TimeEntry::query()->whereIn('team_task_id', $open->pluck('id'))->where('source', 'timer')->whereNull('ended_at')->count(),
        ];
    }

    /** Blocked and overdue tasks of the led spaces, the oldest first. @param Collection<int, TeamTask> $open @param list<int> $led @param array<int, string> $standings @return array{blocked: list<array<string, mixed>>, overdue: list<array<string, mixed>>} */
    private function attention(User $viewer, Collection $open, array $led, array $standings): array
    {
        $today = $this->today()->toDateString();
        $tasks = $this->unfinished($open, $led);
        $row = fn (TeamTask $t): array => $this->row($viewer, $t, $standings);

        return [
            'blocked' => $tasks->where('status', 'blocked')->sortBy('updated_at')->take(10)->map($row)->values()->all(),
            'overdue' => $tasks->filter(fn (TeamTask $t): bool => $t->status !== 'blocked' && $t->due_date !== null && $t->due_date->toDateString() < $today)
                ->sortBy(fn (TeamTask $t): string => $t->due_date->toDateString())->take(10)->map($row)->values()->all(),
        ];
    }

    /** Tasks that wait for a lead's decision: in review, in a space this person leads, the longest waiting first. @param Collection<int, TeamTask> $open @param list<int> $led @param array<int, string> $standings @return list<array<string, mixed>> */
    private function review(User $viewer, Collection $open, array $led, array $standings): array
    {
        return $this->unfinished($open, $led)->where('status', 'in_review')->sortBy('updated_at')->take(20)
            ->map(fn (TeamTask $t): array => $this->row($viewer, $t, $standings))->values()->all();
    }

    /** @param Collection<int, TeamTask> $open @param list<int> $led @return Collection<int, TeamTask> */
    private function unfinished(Collection $open, array $led): Collection
    {
        return $open->whereNull('parent_id')->filter(fn (TeamTask $t): bool => $t->status !== 'done' && in_array($t->list->team_space_id, $led, true));
    }

    /** Spaces nobody leads (or whose leads have all left), for the admin to notice. @param Collection<int, TeamSpace> $spaces @return list<array{id: int, name: string}> */
    private function spacesWithoutLead(Collection $spaces): array
    {
        return $spaces->filter(fn (TeamSpace $s): bool => $s->members->where('pivot.is_lead', true)->where('is_active', true)->isEmpty())
            ->map(fn (TeamSpace $s): array => ['id' => $s->id, 'name' => $s->name])->values()->all();
    }

    /** Counts per list in use. @param Collection<int, TeamTask> $open @param Collection<int, TeamSpace> $spaces @return list<array<string, mixed>> */
    private function progress(Collection $open, Collection $spaces): array
    {
        $today = $this->today()->toDateString();

        return $open->whereNull('parent_id')->groupBy('team_list_id')->map(function (Collection $tasks) use ($today): array {
            $list = $tasks->first()->list;

            return [
                'list_id' => $list->id, 'list' => $list->name, 'space_id' => $list->team_space_id, 'space' => $list->space->name,
                'total' => $tasks->count(),
                'done' => $tasks->where('status', 'done')->count(),
                'open' => $tasks->where('status', '!=', 'done')->count(),
                'blocked' => $tasks->where('status', 'blocked')->count(),
                'overdue' => $tasks->filter(fn (TeamTask $t): bool => $t->status !== 'done' && $t->due_date !== null && $t->due_date->toDateString() < $today)->count(),
            ];
        })->sortBy(fn (array $row): string => $row['space'].' '.$row['list'])->values()->all();
    }

    /** Open tasks and estimated hours per person. An estimate shared by several people is split between them. @param Collection<int, TeamTask> $open @param Collection<int, TeamSpace> $spaces @param list<int> $led @return list<array<string, mixed>> */
    private function workload(Collection $open, Collection $spaces, array $led): array
    {
        $people = $spaces->only($led)->flatMap(fn (TeamSpace $s) => $s->members->where('is_active', true))->unique('id')->sortBy('name');
        // The same tasks the summary and the progress table count: subtasks are steps of their task, not tasks of their own.
        $tasks = $this->unfinished($open, $led);

        return $people->map(function (User $person) use ($tasks): array {
            $mine = $tasks->filter(fn (TeamTask $t): bool => $t->assignees->contains('id', $person->id));

            return [
                'user' => ['id' => $person->id, 'name' => $person->name],
                'open_tasks' => $mine->count(),
                'estimated_hours' => round($mine->sum(fn (TeamTask $t): float => (float) $t->estimate_hours / max(1, $t->assignees->count())), 2),
                'unestimated' => $mine->whereNull('estimate_hours')->count(),
            ];
        })->values()->all();
    }

    /**
     * Logged team task time per person and per list. In a space the viewer leads, everyone's; elsewhere only their own.
     *
     * @param  Collection<int, TeamTask>  $all
     * @param  list<int>  $led
     * @return array<string, mixed>
     */
    private function hours(User $viewer, Collection $all, array $led, string $period, CarbonImmutable $date): array
    {
        [$from, $to] = $this->range($period, $date);
        $byId = $all->keyBy('id');
        $sees = fn (TimeEntry $e): bool => $e->user_id === $viewer->id || in_array($byId[$e->team_task_id]->list->team_space_id, $led, true);
        $entries = $this->entries($byId->keys()->all(), $from, $to)->with('user')->get()->filter($sees);

        $people = $entries->groupBy('user_id')->map(fn (Collection $rows): array => [
            'user' => ['id' => $rows->first()->user_id, 'name' => $rows->first()->user?->name],
            'minutes' => (int) $rows->sum('minutes'),
        ])->sortBy(fn (array $row): string => (string) $row['user']['name'])->values()->all();

        $lists = $entries->groupBy(fn (TimeEntry $e): int => $byId[$e->team_task_id]->team_list_id)
            ->map(function (Collection $rows, int $listId) use ($all, $led, $viewer): array {
                $tasks = $all->where('team_list_id', $listId);
                $list = $tasks->first()->list;
                $leads = in_array($list->team_space_id, $led, true);
                $total = $tasks->flatMap->timeEntries->when(! $leads, fn ($c) => $c->where('user_id', $viewer->id))->sum('minutes');

                return [
                    'list_id' => $listId, 'list' => $list->name, 'space' => $list->space->name,
                    'minutes' => (int) $rows->sum('minutes'),
                    'total_minutes' => (int) $total,
                    // One person's hours against the whole list's estimate would mislead, so only a lead gets it.
                    'estimate_hours' => $leads ? round((float) $tasks->sum('estimate_hours'), 2) : null,
                ];
            })->sortBy(fn (array $row): string => $row['space'].' '.$row['list'])->values()->all();

        return [...$this->describe($period, $from, $to), 'total_minutes' => (int) $entries->sum('minutes'), 'people' => $people, 'lists' => $lists];
    }

    /** @param list<int> $taskIds */
    private function entries(array $taskIds, CarbonImmutable $from, CarbonImmutable $to)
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
