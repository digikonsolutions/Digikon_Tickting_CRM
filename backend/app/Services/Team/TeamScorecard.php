<?php

namespace App\Services\Team;

use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How the departments a person manages are delivering: on time, overdue and how old, sent back after review, how long
 * review and blocks take, time spent against the estimate, and how the work is spread. Several measures side by side and
 * never one score. Only tasks count, not subtasks; archived lists and deleted tasks are left out.
 */
class TeamScorecard
{
    public const PERIODS = [30, 90];

    /** How far back before the period to look for when a review or a block that ended inside it began. */
    private const LOOK_BACK_DAYS = 180;

    public function __construct(private TeamCapacity $capacity) {}

    /** @param list<int> $spaceIds @return array<string, mixed> */
    public function for(array $spaceIds, int $days): array
    {
        $now = CarbonImmutable::now();
        $from = $now->setTimezone(config('app.timezone'))->startOfDay()->subDays($days - 1);
        $spaces = TeamSpace::query()->whereIn('id', $spaceIds)->whereNull('archived_at')->with('members')->orderBy('name')->get();

        return [
            'days' => $days, 'from' => $from->toDateString(), 'to' => $now->setTimezone(config('app.timezone'))->toDateString(),
            'timezone' => config('app.timezone'), 'as_of' => $now->toIso8601String(),
            'departments' => $spaces->map(fn (TeamSpace $space): array => $this->department($space, $from, $now))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function department(TeamSpace $space, CarbonImmutable $from, CarbonImmutable $now): array
    {
        $tasks = fn () => TeamTask::query()->whereNull('parent_id')->whereIn('team_list_id', fn ($q) => $q->select('id')->from('team_lists')->where('team_space_id', $space->id)->whereNull('archived_at'));
        $today = $now->setTimezone(config('app.timezone'))->startOfDay();

        $done = $tasks()->where('status', 'done')->where('completed_at', '>=', $from->setTimezone('UTC'))->withSum('timeEntries as minutes', 'minutes')->get();
        $dated = $done->whereNotNull('due_date');
        $onTime = $dated->filter(fn (TeamTask $t): bool => $t->completed_at->setTimezone(config('app.timezone'))->toDateString() <= $t->due_date->toDateString())->count();
        $estimated = $done->filter(fn (TeamTask $t): bool => $t->estimate_hours > 0 && $t->minutes > 0);

        $late = $tasks()->where('status', '!=', 'done')->whereDate('due_date', '<', $today->toDateString())->get(['id', 'due_date'])
            ->map(fn (TeamTask $t): int => (int) round(CarbonImmutable::parse($t->due_date->toDateString(), config('app.timezone'))->diffInDays($today, true)));

        $moves = $this->statusMoves($tasks()->select('id'), $from);
        $reviews = $this->stays($moves, 'In review', $from);
        $blocks = $this->stays($moves, 'Blocked', $from);
        $sentBack = $reviews->where('to', '!=', 'Done')->count();

        $members = $space->members->where('is_active', true);
        // Work balance is about staff; the administrator is the owner.
        $people = $members->where('role', '!=', \App\Enums\Role::Admin);
        $open = DB::table('team_task_assignees as a')->join('team_tasks as t', 't.id', '=', 'a.team_task_id')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->where('l.team_space_id', $space->id)->whereIn('a.user_id', $people->pluck('id'))->whereNull('t.deleted_at')->whereNull('t.parent_id')->whereNull('l.archived_at')->where('t.status', '!=', 'done')
            ->groupBy('a.user_id')->selectRaw('a.user_id, sum(coalesce(t.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = t.id)) as hours')->pluck('hours', 'user_id');
        $capacity = $this->capacity->for($people->pluck('id'));

        return [
            'id' => $space->id, 'name' => $space->name,
            'managers' => $members->filter(fn (User $p): bool => (bool) $p->pivot->is_lead)->pluck('name')->values()->all(),
            'on_time' => ['finished' => $done->count(), 'with_due_date' => $dated->count(), 'on_time' => $onTime, 'rate' => $this->percent($onTime, $dated->count())],
            'overdue' => ['count' => $late->count(), 'average_days' => $late->isEmpty() ? null : round($late->avg(), 1), 'oldest_days' => $late->isEmpty() ? null : $late->max()],
            'rework' => ['reviewed' => $reviews->count(), 'sent_back' => $sentBack, 'rate' => $this->percent($sentBack, $reviews->count())],
            'review_hours' => $reviews->whereNotNull('hours')->isEmpty() ? null : round($reviews->whereNotNull('hours')->avg('hours'), 1),
            'blocked' => [
                'now' => $tasks()->where('status', 'blocked')->count(),
                'cleared' => $blocks->count(),
                'average_hours' => $blocks->whereNotNull('hours')->isEmpty() ? null : round($blocks->whereNotNull('hours')->avg('hours'), 1),
            ],
            // Above 100 means the work took longer than estimated.
            'estimate' => ['tasks' => $estimated->count(), 'used_percent' => $estimated->isEmpty() ? null : (int) round($estimated->sum('minutes') / 60 / $estimated->sum('estimate_hours') * 100)],
            'balance' => [
                'people' => $people->count(),
                'over' => $people->filter(fn (User $p): bool => (float) ($open[$p->id] ?? 0) > $capacity[$p->id]['capacity'])->count(),
                'without_work' => $people->filter(fn (User $p): bool => ! $open->has($p->id))->count(),
            ],
        ];
    }

    /** Every change of status of these tasks since shortly before the period, oldest first. */
    private function statusMoves($taskIds, CarbonImmutable $from): Collection
    {
        return DB::table('team_task_events')->whereIn('team_task_id', $taskIds)->where('action', 'changed')->where('changes', 'like', '%"Status"%')
            ->where('created_at', '>=', $from->subDays(self::LOOK_BACK_DAYS)->setTimezone('UTC'))->orderBy('id')->get(['team_task_id', 'changes', 'created_at'])
            ->map(function ($event): ?array {
                $change = collect(json_decode((string) $event->changes, true) ?: [])->firstWhere('field', 'Status');

                return $change === null ? null : ['task' => $event->team_task_id, 'from' => $change['from'] ?? null, 'to' => $change['to'] ?? null, 'at' => CarbonImmutable::parse($event->created_at, 'UTC')];
            })->filter()->values();
    }

    /**
     * The times a task left this status during the period: where it went and how long it had been there. The length is
     * unknown when its arrival is not in the history (a task created that way).
     *
     * @return Collection<int, array{to: string|null, hours: float|null}>
     */
    private function stays(Collection $moves, string $status, CarbonImmutable $from): Collection
    {
        $since = [];
        $stays = [];
        foreach ($moves as $move) {
            if ($move['from'] === $status) {
                if ($move['at']->greaterThanOrEqualTo($from)) {
                    $stays[] = ['to' => $move['to'], 'hours' => isset($since[$move['task']]) ? $since[$move['task']]->diffInMinutes($move['at'], true) / 60 : null];
                }
                unset($since[$move['task']]);
            }
            if ($move['to'] === $status) {
                $since[$move['task']] = $move['at'];
            }
        }

        return collect($stays);
    }

    private function percent(int $part, int $whole): ?int
    {
        return $whole === 0 ? null : (int) round($part / $whole * 100);
    }
}
