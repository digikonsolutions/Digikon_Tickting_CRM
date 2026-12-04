<?php

namespace App\Services\Team;

use Illuminate\Support\Facades\DB;

/**
 * The picture of a department (or of all the departments a person can open): how much moved in the last 7 days, where
 * the work stands, what is urgent, what kinds of work there are, who carries it and what happened lately. Everything is
 * counted in the database so it stays quick for a department of thousands of tasks.
 */
class TeamSummary
{
    /** @param  list<int>  $spaceIds */
    public function for(array $spaceIds): array
    {
        $today = now(config('app.timezone'));
        $week = $today->copy()->subDays(7);
        $tasks = fn () => DB::table('team_tasks as t')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->whereIn('l.team_space_id', $spaceIds)->whereNull('l.archived_at')->whereNull('t.deleted_at')->whereNull('t.parent_id');

        $counts = (clone $tasks())->selectRaw(
            "sum(t.status = 'done' and t.completed_at >= ?) as completed, sum(t.updated_at >= ?) as updated, sum(t.created_at >= ?) as created,
             sum(t.status != 'done' and t.due_date between ? and ?) as due_soon, count(*) as total, sum(t.status != 'done' and t.due_date < ?) as overdue",
            [$week, $week, $week, $today->toDateString(), $today->copy()->addDays(7)->toDateString(), $today->toDateString()],
        )->first();

        $statuses = $tasks()->groupBy('t.status')->pluck(DB::raw('count(*)'), 't.status');
        $priorities = $tasks()->where('t.status', '!=', 'done')->groupBy('t.priority')->pluck(DB::raw('count(*)'), 't.priority');
        $kinds = $tasks()->leftJoin('team_kinds as k', 'k.id', '=', 't.team_kind_id')->groupBy('k.name')->selectRaw('coalesce(k.name, ?) as name, count(*) as total', ['No kind'])->orderByDesc('total')->get();
        $load = $tasks()->join('team_task_assignees as a', 'a.team_task_id', '=', 't.id')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('t.status', '!=', 'done')->groupBy('u.id', 'u.name')->selectRaw('u.id, u.name, count(*) as open')->orderByDesc('open')->limit(8)->get();

        $activity = DB::table('team_task_events as e')->join('team_tasks as t', 't.id', '=', 'e.team_task_id')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')->whereIn('l.team_space_id', $spaceIds)->whereNull('t.deleted_at')
            ->orderByDesc('e.id')->limit(12)->get(['e.id', 'e.action', 'e.changes', 'e.created_at', 'u.name as actor', 't.id as task_id', 't.title', 'l.team_space_id as space_id'])
            ->map(function ($event): array {
                $changes = json_decode((string) $event->changes, true) ?: [];
                $status = collect($changes)->firstWhere('field', 'Status');

                return [
                    'id' => $event->id, 'actor' => $event->actor, 'task_id' => $event->task_id, 'task' => $event->title, 'space_id' => $event->space_id,
                    'what' => match (true) {
                        $event->action === 'created' => 'created',
                        $status !== null => 'moved to '.($status['to'] ?? 'a new status'),
                        $event->action === 'changed' => 'updated',
                        default => str_replace('_', ' ', $event->action),
                    },
                    'at' => \Illuminate\Support\Carbon::parse($event->created_at)->toIso8601String(),
                ];
            })->all();

        return [
            'week' => ['completed' => (int) $counts->completed, 'updated' => (int) $counts->updated, 'created' => (int) $counts->created, 'due_soon' => (int) $counts->due_soon],
            'total' => (int) $counts->total, 'overdue' => (int) $counts->overdue,
            'statuses' => collect(['todo', 'in_progress', 'in_review', 'blocked', 'done'])->map(fn (string $key): array => ['key' => $key, 'count' => (int) ($statuses[$key] ?? 0)])->all(),
            'priorities' => collect(['urgent', 'high', 'normal', 'low'])->map(fn (string $key): array => ['key' => $key, 'count' => (int) ($priorities[$key] ?? 0)])->all(),
            'kinds' => $kinds->map(fn ($k): array => ['name' => $k->name, 'count' => (int) $k->total])->all(),
            'load' => $load->map(fn ($p): array => ['id' => $p->id, 'name' => $p->name, 'open' => (int) $p->open])->all(),
            'activity' => $activity,
        ];
    }
}
