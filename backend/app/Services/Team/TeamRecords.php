<?php

namespace App\Services\Team;

use App\Models\AuditLog;
use App\Models\TeamTask;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The administrator's view of snapshots and browser activity recorded on team tasks (docs/team-tasks-plan.md, section 7).
 * Only the admin routes use this: department leads and employees have no way to these records, and agencies never get a record
 * that carries a team task. Opening the view of a task or of a person's team work is written to the audit log.
 */
class TeamRecords
{
    public const RULES = ['team_task_id' => ['sometimes', 'integer'], 'team_only' => ['sometimes', 'boolean']];

    /** Several requests make up one screen: one log line covers them. */
    private const ONE_VIEW_SECONDS = 60;

    /**
     * @param  array<string, mixed>  $filters  validated with RULES
     */
    public function filter(Builder $query, Request $request, array $filters, int|string|null $employeeId): Builder
    {
        if (isset($filters['team_task_id'])) {
            $task = TeamTask::query()->findOrFail($filters['team_task_id']);
            $this->viewed($request, $task);

            // A task's records include those of its subtasks.
            return $query->whereIn('team_task_id', TeamTask::query()->where('id', $task->id)->orWhere('parent_id', $task->id)->pluck('id'));
        }
        if (! empty($filters['team_only'])) {
            abort_if($employeeId === null, 422, 'Choose whose team task records to open.');
            $this->viewed($request, User::query()->findOrFail($employeeId));

            return $query->whereNotNull('team_task_id');
        }

        return $query;
    }

    /** @return array{id: int, title: string, space_id: int}|null */
    public static function describe(?TeamTask $task): ?array
    {
        return $task === null ? null : ['id' => $task->id, 'title' => $task->title, 'space_id' => $task->list->team_space_id];
    }

    private function viewed(Request $request, TeamTask|User $subject): void
    {
        // Cache::add succeeds for one caller only, so requests arriving together still write one line.
        if (Cache::add('team-records-view:'.$request->user()->id.':'.$subject::class.':'.$subject->id, true, self::ONE_VIEW_SECONDS)) {
            AuditLog::record($request->user(), 'viewed_team_activity', $subject, $request);
        }
    }
}
