<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who may do what in Team tasks (docs/team-tasks-plan.md, section 4). Asked on every request.
 * The admin may do everything; "lead" is a setting on a person's membership of one space.
 */
class TeamAccess
{
    public function isAdmin(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    /** @return 'admin'|'lead'|'member'|null null: the space does not exist for this person */
    public function standing(User $user, TeamSpace $space): ?string
    {
        if ($this->isAdmin($user)) {
            return 'admin';
        }
        if ($user->role !== Role::Employee || $space->archived_at !== null) {
            return null;
        }
        $row = DB::table('team_space_members')->where('team_space_id', $space->id)->where('user_id', $user->id)->first();

        return $row === null ? null : ($row->is_lead ? 'lead' : 'member');
    }

    /** @return Builder<TeamSpace> */
    public function visibleSpaces(User $user): Builder
    {
        $query = TeamSpace::query()->orderBy('name');
        if (! $this->isAdmin($user)) {
            $query->whereNull('archived_at')->whereIn('id', DB::table('team_space_members')->where('user_id', $user->id)->select('team_space_id'));
        }

        return $query;
    }

    /** The person's standing in the space, or "not found". */
    public function enterSpace(User $user, TeamSpace $space): string
    {
        $standing = $this->standing($user, $space);
        abort_if($standing === null, 404);

        return $standing;
    }

    /** An archived list is put away: only the admin still sees it. */
    public function enterList(User $user, TeamList $list): string
    {
        $standing = $this->enterSpace($user, $list->space);
        abort_if($list->archived_at !== null && $standing !== 'admin', 404);

        return $standing;
    }

    public function enterTask(User $user, TeamTask $task): string
    {
        return $this->enterList($user, $task->list);
    }

    /** Nothing is added to or changed in a space or list that has been put away. */
    public function requireOpen(TeamList $list): void
    {
        abort_if($list->archived_at !== null || $list->space->archived_at !== null, 422, 'This is archived. Restore it before changing it.');
    }

    public function leads(string $standing): bool
    {
        return $standing === 'admin' || $standing === 'lead';
    }

    public function canChangeStatus(User $user, TeamTask $task, string $standing): bool
    {
        return $this->leads($standing)
            || $task->created_by_id === $user->id
            || $task->assignees->contains('id', $user->id)
            // The reviewer decides on a task that waits for them.
            || ($task->reviewer_id === $user->id && $task->status === 'in_review');
    }

    /** Who may count a task as done. With a reviewer named, only the reviewer, a department lead or the admin. */
    public function canApprove(User $user, TeamTask $task, string $standing): bool
    {
        if ($task->reviewer_id === null || $this->leads($standing)) {
            return $this->canChangeStatus($user, $task, $standing);
        }

        return $task->reviewer_id === $user->id;
    }

    /** Whether time is logged (or running) on the task or on a subtask that would go with it. */
    public function hasTime(TeamTask $task): bool
    {
        return $task->timeEntries->isNotEmpty() || $task->subtasks->contains(fn (TeamTask $sub): bool => $sub->timeEntries->isNotEmpty());
    }

    /** Nothing with time on it is deleted. A member removes only what they made themselves, including every subtask that would go with it. */
    public function canDelete(User $user, TeamTask $task, string $standing): bool
    {
        if ($this->hasTime($task)) {
            return false;
        }

        return $this->leads($standing)
            || ($task->created_by_id === $user->id && $task->subtasks->every(fn (TeamTask $sub): bool => $sub->created_by_id === $user->id));
    }

    /** @return list<int> the spaces whose people and hours this person oversees */
    public function ledSpaceIds(User $user): array
    {
        if ($this->isAdmin($user)) {
            return TeamSpace::query()->pluck('id')->all();
        }

        return $this->visibleSpaces($user)->whereIn('id', DB::table('team_space_members')->where('user_id', $user->id)->where('is_lead', true)->select('team_space_id'))->pluck('id')->all();
    }
}
