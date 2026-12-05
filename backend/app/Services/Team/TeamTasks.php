<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\TeamKind;
use App\Models\TeamList;
use App\Models\TeamTag;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\TeamTaskNotice;
use App\Services\TimeTracker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Creating and changing tasks: the rules, the history and the notifications live here. */
class TeamTasks
{
    /** Fields a person edits, with the name the history shows. */
    private const LABELS = [
        'title' => 'Title', 'description' => 'Description', 'team_kind_id' => 'Kind of work', 'status' => 'Status',
        'priority' => 'Priority', 'start_date' => 'Start date', 'due_date' => 'Due date', 'estimate_hours' => 'Estimate',
        'blocked_reason' => 'Blocked reason', 'reviewer_id' => 'Reviewer', 'acceptance_criteria' => 'Acceptance criteria', 'required_skills' => 'Needed skills', 'team_list_id' => 'List', 'repeat_every' => 'Repeats', 'team_status_id' => 'Step',
    ];

    public function __construct(private TeamAccess $access, private TimeTracker $time, private TeamRepeats $repeats, private TeamExtras $extras, private TeamAutomations $automations) {}

    /** @param array<string, mixed> $data validated task fields, optionally with assignee_ids */
    public function create(User $actor, TeamList $list, string $standing, array $data, ?TeamTask $parent = null): TeamTask
    {
        $ids = $this->ids($data['assignee_ids'] ?? []);
        $this->checkAssignees($actor, $list, $standing, [], $ids);
        $new = new TeamTask(['parent_id' => $parent?->id, 'created_by_id' => $actor->id]);
        $this->checkReview($actor, $list, $standing, $new, $data, $ids);
        $this->checkRepeat($new, $standing, $data);
        $data = $this->settle($new, $this->extras->resolveStep($data, $list->team_space_id, $list->id));

        $task = DB::transaction(function () use ($actor, $list, $data, $ids, $parent): TeamTask {
            $task = TeamTask::create([
                ...collect($data)->only(array_keys(self::LABELS))->all(),
                'completed_at' => $data['status'] === 'done' ? now() : null,
                'repeat_day' => $data['repeat_day'] ?? null,
                'team_list_id' => $list->id,
                'parent_id' => $parent?->id,
                'created_by_id' => $actor->id,
            ]);
            $task->assignees()->sync($ids);
            $this->setRoles($task, $data['assignee_roles'] ?? []);
            $this->setTags($task, $list->team_space_id, $data['tags'] ?? []);
            $this->extras->saveFields($task, $list->team_space_id, $data['fields'] ?? []);
            $task->events()->create(['user_id' => $actor->id, 'action' => 'created']);
            $parent?->events()->create(['user_id' => $actor->id, 'action' => 'subtask_added', 'changes' => [['field' => 'Subtask', 'to' => $task->title]]]);

            return $task;
        });

        $task->load('assignees', 'list.space');
        $this->tellAssigned($actor, $task, $ids);
        $this->tellStatus($actor, $task);
        $this->automate($actor, $task, 'created');
        if ($task->status !== 'todo') {
            $this->automate($actor, $task, $task->status);
        }

        return $task;
    }

    /**
     * What each assignee is on this task, by user id. Only people on the task are touched; an empty text clears the role.
     *
     * @param  array<int|string, mixed>  $roles
     * @return array{from: string, to: string}|null the change, or null when nothing changed
     */
    private function setRoles(TeamTask $task, array $roles): ?array
    {
        $task->unsetRelation('assignees')->load('assignees');
        $from = [];
        $to = [];
        foreach ($task->assignees as $person) {
            if (! array_key_exists($person->id, $roles) && ! array_key_exists((string) $person->id, $roles)) {
                continue;
            }
            $new = trim((string) ($roles[$person->id] ?? $roles[(string) $person->id])) ?: null;
            if ($new === $person->pivot->role) {
                continue;
            }
            $task->assignees()->updateExistingPivot($person->id, ['role' => $new]);
            $from[] = $person->name.': '.($person->pivot->role ?? 'none');
            $to[] = $person->name.': '.($new ?? 'none');
        }

        return $from === [] ? null : ['from' => implode(', ', $from), 'to' => implode(', ', $to)];
    }
    /** @param array<string, mixed> $data only the fields being changed */
    public function update(User $actor, TeamTask $task, string $standing, array $data): TeamTask
    {
        $task->loadMissing('assignees', 'list.space');
        $before = $task->assignees->pluck('id')->all();
        $after = array_key_exists('assignee_ids', $data) ? $this->ids($data['assignee_ids']) : $before;
        $this->checkAssignees($actor, $task->list, $standing, $before, $after);
        if (! $this->access->leads($standing) && array_key_exists('assignee_roles', $data)) {
            abort_if(array_diff(array_map('intval', array_keys($data['assignee_roles'])), $this->access->assignableIds($actor, $task->list->space, $standing)) !== [], 403, 'You can only set your own role on a task, or that of someone in a team you lead.');
        }

        $data = $this->extras->resolveStep($data, $task->list->team_space_id, (int) ($data['team_list_id'] ?? $task->team_list_id));
        $statusMoves = (isset($data['status']) && $data['status'] !== $task->status)
            || (array_key_exists('team_status_id', $data) && $data['team_status_id'] !== $task->team_status_id);
        $reasonMoves = array_key_exists('blocked_reason', $data) && trim((string) $data['blocked_reason']) !== (string) $task->blocked_reason;
        abort_if(($statusMoves || $reasonMoves) && ! $this->access->canChangeStatus($actor, $task, $standing), 403, 'You can change the status of tasks assigned to you or created by you.');

        if (isset($data['team_list_id']) && (int) $data['team_list_id'] !== $task->team_list_id) {
            abort_if($task->parent_id !== null, 422, 'A subtask stays with its task.');
            $target = TeamList::find($data['team_list_id']);
            if ($target === null || $target->team_space_id !== $task->list->team_space_id || $target->archived_at !== null) {
                throw ValidationException::withMessages(['team_list_id' => 'Choose a list of this department.']);
            }
        }

        $this->checkReview($actor, $task->list, $standing, $task, $data, $after);
        $this->checkRepeat($task, $standing, $data);
        $data = $this->settle($task, $data);
        $oldStatus = $task->status;
        $approver = $this->access->canApprove($actor, $task, $standing);
        abort_if($data['status'] === 'done' && $oldStatus !== 'done' && ! $approver, 403, 'This task has a reviewer. Move it to In review; the reviewer or a department lead approves it.');
        if ($data['status'] === 'done' && $oldStatus !== 'done') {
            $this->extras->requireNothingOpen($task);
        }

        $reviews = $this->access->leads($standing) || $task->reviewer_id === $actor->id || ($task->reviewer_id === null && $this->access->leadsAssignee($actor, $task));

        DB::transaction(function () use ($actor, $task, $data, $before, $after): void {
            $task->fill(collect($data)->only([...array_keys(self::LABELS), 'repeat_day'])->all());
            $changes = $this->changes($task);
            $task->save();
            if (isset($changes['List'])) {
                $task->subtasks()->update(['team_list_id' => $task->team_list_id]);
            }
            $changes = array_values($changes);

            if (array_diff($before, $after) !== [] || array_diff($after, $before) !== []) {
                $changes[] = ['field' => 'Assignees', 'from' => $this->names($before), 'to' => $this->names($after)];
                $task->assignees()->sync($after);
            }
            if (array_key_exists('assignee_roles', $data) && ($role = $this->setRoles($task, $data['assignee_roles'])) !== null) {
                $changes[] = ['field' => 'Roles', ...$role];
            }
            if (array_key_exists('tags', $data)) {
                $tags = $this->setTags($task, $task->list->team_space_id, $data['tags']);
                if ($tags !== null) {
                    $changes[] = ['field' => 'Tags', ...$tags];
                }
            }
            if (array_key_exists('fields', $data)) {
                $changes = [...$changes, ...$this->extras->saveFields($task, $task->list->team_space_id, $data['fields'] ?? [])];
            }
            if ($changes !== []) {
                $task->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => $changes]);
            }
            // A finished task stops every timer on it; someone taken off it stops theirs.
            if (isset($data['status']) && $task->status === 'done') {
                $this->time->stopForTeamTasks([$task->id], 'task_done');
                // Finishing a repeating task brings the next one straight away.
                if ($task->repeat_every !== null) {
                    $this->repeats->makeNext($task, $actor);
                }
            }
            $off = array_values(array_diff($before, $after));
            if ($off !== []) {
                $this->time->stopForTeamTasks([$task->id], 'unassigned', $off);
            }
        });

        $task->load('assignees', 'list.space');
        $this->tellAssigned($actor, $task, array_values(array_diff($after, $before)));
        if ($task->status !== $oldStatus) {
            $this->tellStatus($actor, $task);
            $this->tellReviewed($actor, $task, $oldStatus, $reviews);
            $this->automate($actor, $task, $task->status);
        }

        return $task;
    }

    /**
     * Moves a task, with its subtasks, to a list of another department. The history, comments, files and time go along;
     * what belongs to the old space does not: custom steps and fields are dropped, tags are matched by name, and
     * people who are not in the new space come off the task.
     */
    public function moveToSpace(User $actor, TeamTask $task, string $standing, TeamList $target): TeamTask
    {
        $task->loadMissing('assignees', 'list.space', 'subtasks.assignees', 'tags');
        $from = $task->list->space;
        $to = $target->space;
        abort_if($task->parent_id !== null, 422, 'A subtask stays with its task.');
        abort_if($to->id === $from->id, 422, 'The task is already in this department. Choose a list of another department.');
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can move a task.');
        abort_unless($this->access->leads((string) $this->access->standing($actor, $to)), 403, 'You can move a task only to a department you lead.');
        abort_if($target->archived_at !== null || $to->archived_at !== null, 422, 'That list is archived.');

        $members = $to->members()->where('users.is_active', true)->pluck('users.id')->all();
        $dropped = collect();
        DB::transaction(function () use ($actor, $task, $from, $to, $target, $members, $dropped): void {
            foreach ([$task, ...$task->subtasks->all()] as $item) {
                $names = $item->tags()->pluck('name')->all();
                $before = $item->assignees->pluck('id')->all();
                $after = array_values(array_intersect($before, $members));
                $item->forceFill(['team_list_id' => $target->id, 'team_status_id' => null])->save();
                if ($item->reviewer_id !== null && ! in_array($item->reviewer_id, $members, true) && ! User::query()->whereKey($item->reviewer_id)->where('role', Role::Admin->value)->exists()) {
                    $item->forceFill(['reviewer_id' => null])->save();
                }
                $item->fieldValues()->delete();
                $this->setTags($item, $to->id, $names);
                if ($after !== $before) {
                    $item->assignees()->sync($after);
                    $dropped->push(...array_diff($before, $after));
                    $this->time->stopForTeamTasks([$item->id], 'unassigned', array_values(array_diff($before, $after)));
                }
                $item->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => [
                    ['field' => 'Department', 'from' => $from->name, 'to' => $to->name],
                    ...($after !== $before ? [['field' => 'Assignees', 'from' => $this->names($before), 'to' => $this->names($after)]] : []),
                ]]);
            }
            $this->dropUnusedTags($from->id);
        });

        $task->unsetRelations()->load('assignees', 'list.space');
        $this->tell($actor, $task, $task->assignees, 'Your task moved to another department', "{$actor->name} moved \"{$task->title}\" from {$from->name} to {$to->name}.");

        return $task;
    }

    /** The people on a task hear when whoever reviews it decides: approved, or sent back (the reason is in a comment). */
    private function tellReviewed(User $actor, TeamTask $task, string $oldStatus, bool $reviews): void
    {
        if ($oldStatus !== 'in_review' || ! $reviews) {
            return;
        }
        if ($task->status === 'done') {
            $this->tell($actor, $task, $task->assignees, 'Your task was approved', "{$actor->name} approved \"{$task->title}\".");
        } elseif ($task->status !== 'in_review') {
            $this->tell($actor, $task, $task->assignees, 'Your task was sent back', "{$actor->name} moved \"{$task->title}\" back to ".(TeamTask::STATUSES[$task->status] ?? $task->status).'. Check the comments for what to change.');
        }
    }

    private function automate(User $actor, TeamTask $task, string $trigger): void
    {
        $this->automations->run($task, $trigger, $actor, fn (TeamTask $about, Collection $people, string $title, string $body) => $this->tell($actor, $about, $people, $title, $body));
    }

    /** Takes people who left a space off its tasks, and says so in each task's history. @param list<int> $userIds */
    public function release(User $actor, int $spaceId, array $userIds, ?User $handTo = null): void
    {
        if ($userIds === []) {
            return;
        }
        $this->dropReviewers($actor, TeamTask::query()->whereHas('list', fn ($q) => $q->where('team_space_id', $spaceId)), $userIds);
        $tasks = TeamTask::query()
            ->whereHas('list', fn ($q) => $q->where('team_space_id', $spaceId))
            ->whereHas('assignees', fn ($q) => $q->whereIn('users.id', $userIds))
            ->with('assignees', 'list.space')->get();

        $given = collect();
        foreach ($tasks as $task) {
            $before = $task->assignees->pluck('id')->all();
            $after = array_values(array_diff($before, $userIds));
            // Work that is still open goes to the person chosen, so it never ends up with nobody.
            if ($handTo !== null && $task->status !== 'done' && ! in_array($handTo->id, $after, true)) {
                $after[] = $handTo->id;
                $given->push($task);
            }
            $task->assignees()->sync($after);
            $task->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => [['field' => 'Assignees', 'from' => $this->names($before), 'to' => $this->names($after)]]]);
        }
        $this->time->stopForTeamTasks($tasks->pluck('id'), 'unassigned', $userIds);
        if ($handTo !== null && $given->isNotEmpty()) {
            $count = $given->count();
            $this->tell($actor, $given->first(), collect([$handTo]), 'Tasks were handed over to you', $count === 1
                ? "{$actor->name} gave you \"{$given->first()->title}\"."
                : "{$actor->name} gave you {$count} open tasks, among them \"{$given->first()->title}\".");
        }
    }

    /**
     * A deactivated person cannot do the work, so their open tasks lose them as an assignee (the history says so), and
     * the department lead of each space, or the admin when it has none, hears how many tasks now need someone. Finished
     * tasks keep their people. The person stays a member of the space, so the record of who was there is kept.
     */
    public function releaseDeactivated(User $actor, User $person): void
    {
        $this->dropReviewers($actor, TeamTask::query(), [$person->id]);
        $tasks = TeamTask::query()->where('status', '!=', 'done')
            ->whereHas('assignees', fn ($q) => $q->where('users.id', $person->id))
            ->with('assignees', 'list.space.members')->get();

        foreach ($tasks as $task) {
            $before = $task->assignees->pluck('id')->all();
            $after = array_values(array_diff($before, [$person->id]));
            $task->assignees()->sync($after);
            $task->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => [['field' => 'Assignees', 'from' => $this->names($before), 'to' => $this->names($after)]]]);
        }
        $this->time->stopForTeamTasks($tasks->pluck('id'), 'unassigned', [$person->id]);

        foreach ($tasks->groupBy(fn (TeamTask $task): int => $task->list->team_space_id) as $inSpace) {
            $space = $inSpace->first()->list->space;
            $leads = $space->members->filter(fn (User $member): bool => (bool) $member->pivot->is_lead && $member->is_active);
            $who = $leads->isNotEmpty() ? $leads : User::query()->where('role', Role::Admin->value)->where('is_active', true)->get();
            $count = $inSpace->count();
            $this->tell($actor, $inSpace->first(), $who, 'Tasks need someone new', $count === 1
                ? "{$person->name} was deactivated. \"{$inSpace->first()->title}\" in {$space->name} has nobody assigned now."
                : "{$person->name} was deactivated. {$count} open tasks in {$space->name} have nobody assigned now, among them \"{$inSpace->first()->title}\".");
        }
    }

    /** Someone who left cannot review any more; finished tasks keep who reviewed them. The admin stays able to. @param list<int> $userIds */
    private function dropReviewers(User $actor, \Illuminate\Database\Eloquent\Builder $tasks, array $userIds): void
    {
        $stay = User::query()->whereIn('id', $userIds)->where('role', Role::Admin->value)->where('is_active', true)->pluck('id')->all();
        foreach ($tasks->where('status', '!=', 'done')->whereIn('reviewer_id', array_diff($userIds, $stay))->with('reviewer')->get() as $task) {
            $task->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => [['field' => 'Reviewer', 'from' => $task->reviewer?->name, 'to' => null]]]);
            $task->forceFill(['reviewer_id' => null])->save();
        }
    }

    /**
     * Naming the reviewer is a lead's decision; what "done" means is also its creator's. The reviewer belongs to the
     * department (or is an administrator) and is not one of the people doing the work.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $assignees  the people on the task once this change is made
     */
    private function checkReview(User $actor, TeamList $list, string $standing, TeamTask $task, array $data, array $assignees): void
    {
        $reviewer = array_key_exists('reviewer_id', $data) ? ($data['reviewer_id'] === null ? null : (int) $data['reviewer_id']) : $task->reviewer_id;
        $changed = $reviewer !== $task->reviewer_id;
        abort_if($changed && ! $this->access->leads($standing), 403, 'Only a department lead or the admin names the reviewer.');
        if (array_key_exists('acceptance_criteria', $data) && trim((string) $data['acceptance_criteria']) !== trim((string) $task->acceptance_criteria)) {
            abort_unless($this->access->leads($standing) || $task->created_by_id === $actor->id, 403, 'Only a department lead or whoever created the task changes its acceptance criteria.');
        }
        if ($reviewer === null) {
            return;
        }
        if ($changed) {
            $allowed = $list->space->members()->where('users.id', $reviewer)->where('users.is_active', true)->exists()
                || User::query()->whereKey($reviewer)->where('role', Role::Admin->value)->where('is_active', true)->exists();
            if (! $allowed) {
                throw ValidationException::withMessages(['reviewer_id' => 'Choose a member of this department or an administrator.']);
            }
        }
        // Checked when either side changes, so an old task is never stuck.
        if (($changed || array_key_exists('assignee_ids', $data)) && in_array($reviewer, $assignees, true)) {
            throw ValidationException::withMessages(['reviewer_id' => 'The reviewer cannot also be one of the people doing the task.']);
        }
    }

    /**
     * Gives the task exactly these tags, making new ones as needed and dropping those nothing carries any more.
     *
     * @param  list<string|null>  $names
     * @return array{from: string|null, to: string|null}|null null: nothing changed
     */
    private function setTags(TeamTask $task, int $spaceId, array $names): ?array
    {
        $before = $task->tags()->pluck('name', 'team_tags.id');
        $chosen = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
            if ($name === '') {
                continue;
            }
            // The same word in other capitals is the same tag.
            $tag = TeamTag::query()->where('team_space_id', $spaceId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first()
                ?? TeamTag::create(['team_space_id' => $spaceId, 'name' => $name]);
            $chosen[$tag->id] = $tag->name;
        }
        if ($before->keys()->sort()->values()->all() === collect(array_keys($chosen))->sort()->values()->all()) {
            return null;
        }
        $task->tags()->sync(array_keys($chosen));
        $this->dropUnusedTags($spaceId);
        $words = fn (array $names): ?string => $names === [] ? null : collect($names)->sort()->implode(', ');

        return ['from' => $words($before->values()->all()), 'to' => $words(array_values($chosen))];
    }

    public function dropUnusedTags(int $spaceId): void
    {
        TeamTag::query()->where('team_space_id', $spaceId)
            ->whereNotIn('id', DB::table('team_task_tags')->select('team_tag_id'))->delete();
    }

    /** Skill names tidied: no empty ones, and the same word in other capitals only once. @param array<int, string|null> $names @return list<string> */
    public static function skills(array $names): array
    {
        return collect($names)->map(fn ($name): string => trim((string) preg_replace('/\s+/u', ' ', (string) $name)))
            ->filter(fn (string $name): bool => $name !== '')->unique(fn (string $name): string => mb_strtolower($name))->values()->all();
    }

    /** Rules that need the task as it will be: dates in order, and a reason exactly while blocked. @param array<string, mixed> $data @return array<string, mixed> */
    private function settle(TeamTask $task, array $data): array
    {
        $start = array_key_exists('start_date', $data) ? $data['start_date'] : $task->start_date?->toDateString();
        $due = array_key_exists('due_date', $data) ? $data['due_date'] : $task->due_date?->toDateString();
        if ($start && $due && $due < $start) {
            throw ValidationException::withMessages(['due_date' => 'The due date cannot be before the start date.']);
        }

        if (array_key_exists('priority', $data) && $data['priority'] === null) {
            $data['priority'] = 'normal';
        }

        if (array_key_exists('required_skills', $data)) {
            $data['required_skills'] = self::skills($data['required_skills'] ?? []) ?: null;
        }

        $status = $data['status'] ?? $task->status ?? 'todo';
        if ($status === 'blocked') {
            $reason = trim((string) (array_key_exists('blocked_reason', $data) ? $data['blocked_reason'] : $task->blocked_reason));
            if ($reason === '') {
                throw ValidationException::withMessages(['blocked_reason' => 'Say what the task is blocked by.']);
            }
            $data['blocked_reason'] = $reason;
        } else {
            $data['blocked_reason'] = null;
        }
        $data['status'] = $status;

        $every = array_key_exists('repeat_every', $data) ? $data['repeat_every'] : $task->repeat_every;
        if ($every !== null) {
            if (! $due) {
                throw ValidationException::withMessages(['due_date' => 'A repeating task needs a due date.']);
            }
            // A new rhythm or a new date sets the day of the month the series aims for.
            if (! $task->exists || $every !== $task->repeat_every || $due !== $task->due_date?->toDateString()) {
                $data['repeat_day'] = (int) substr($due, 8, 2);
            }
        } else {
            $data['repeat_day'] = null;
        }

        if ($task->exists && $status !== $task->status) {
            $task->completed_at = $status === 'done' ? now() : null;
        }

        return $data;
    }

    /** Repeating work is planning, so the lead or the admin sets it, on a task and not on a step of one. @param array<string, mixed> $data */
    private function checkRepeat(TeamTask $task, string $standing, array $data): void
    {
        if (! array_key_exists('repeat_every', $data) || $data['repeat_every'] === $task->repeat_every) {
            return;
        }
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can change how a task repeats.');
        if ($data['repeat_every'] !== null && $task->parent_id !== null) {
            throw ValidationException::withMessages(['repeat_every' => 'A subtask repeats with its task.']);
        }
    }

    /** @param list<int> $before @param list<int> $after */
    private function checkAssignees(User $actor, TeamList $list, string $standing, array $before, array $after): void
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if (! $this->access->leads($standing)) {
            abort_if(array_diff([...$added, ...$removed], $this->access->assignableIds($actor, $list->space, $standing)) !== [], 403, 'You can only assign or unassign yourself and the people in a team you lead.');
        }
        if ($added === []) {
            return;
        }
        $allowed = $list->space->members()->where('users.is_active', true)->pluck('users.id')->all();
        if (array_diff($added, $allowed) !== []) {
            throw ValidationException::withMessages(['assignee_ids' => 'Only members of this department can be assigned.']);
        }
    }

    /** @return array<string, array{field: string, from?: string|null, to?: string|null}> keyed by the shown name */
    private function changes(TeamTask $task): array
    {
        $changes = [];
        foreach (array_keys($task->getDirty()) as $key) {
            $label = self::LABELS[$key] ?? null;
            if ($label === null) {
                continue;
            }
            // The description is long text: the history says that it changed, not both versions.
            $changes[$label] = in_array($key, ['description', 'acceptance_criteria'], true)
                ? ['field' => $label]
                : ['field' => $label, 'from' => $this->shown($key, $task->getOriginal($key)), 'to' => $this->shown($key, $task->getAttribute($key))];
        }

        return $changes;
    }

    private function shown(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_array($value)) {
            return implode(', ', $value);
        }

        return match ($key) {
            'status' => TeamTask::STATUSES[$value] ?? (string) $value,
            'repeat_every' => TeamTask::REPEATS[$value] ?? (string) $value,
            'priority' => TeamTask::PRIORITIES[$value] ?? (string) $value,
            'reviewer_id' => User::find($value)?->name,
            'team_kind_id' => TeamKind::find($value)?->name,
            'team_list_id' => TeamList::find($value)?->name,
            'team_status_id' => \App\Models\TeamStatus::find($value)?->name,
            'start_date', 'due_date' => substr($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value, 0, 10),
            'estimate_hours' => (float) $value.' h',
            default => (string) $value,
        };
    }

    /** @param list<int> $ids */
    private function names(array $ids): ?string
    {
        return $ids === [] ? null : User::query()->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode(', ');
    }

    /** @return list<int> */
    private function ids(mixed $values): array
    {
        return array_values(array_unique(array_map('intval', (array) $values)));
    }

    /** @param list<int> $userIds the people newly assigned */
    private function tellAssigned(User $actor, TeamTask $task, array $userIds): void
    {
        $this->tell($actor, $task, User::query()->whereIn('id', $userIds)->get(), 'You were assigned a task', "{$actor->name} assigned you \"{$task->title}\" in {$task->list->space->name}.");
    }

    private function tellStatus(User $actor, TeamTask $task): void
    {
        $leads = $task->list->space->members()->wherePivot('is_lead', true)->get();
        if ($task->status === 'blocked') {
            $people = $leads->concat($task->creator ? [$task->creator] : [])->unique('id');
            $this->tell($actor, $task, $people, 'A task is blocked', "{$actor->name} marked \"{$task->title}\" as blocked: {$task->blocked_reason}");
        } elseif ($task->status === 'in_review') {
            // A named reviewer is asked; without one the department leads are.
            $reviewer = $task->reviewer_id !== null ? User::query()->where('is_active', true)->whereKey($task->reviewer_id)->get() : collect();
            $this->tell($actor, $task, $reviewer->isNotEmpty() ? $reviewer : $leads->concat($this->teamLeadsOf($task))->unique('id'), 'A task is ready for review', "{$actor->name} moved \"{$task->title}\" to In review.");
        }
    }

    /** The team leads of the people on a task, who review it first. @return Collection<int, User> */
    private function teamLeadsOf(TeamTask $task): Collection
    {
        $ids = DB::table('team_groups as g')->join('team_group_members as m', 'm.team_group_id', '=', 'g.id')
            ->where('g.team_space_id', $task->list->team_space_id)->whereIn('m.user_id', $task->assignees->pluck('id'))->whereNotNull('g.lead_id')
            ->whereColumn('g.lead_id', '!=', 'm.user_id')->pluck('g.lead_id');

        return User::query()->where('is_active', true)->whereIn('id', $ids)->get()->toBase();
    }

    /** Nobody hears about their own action, or about a space they can no longer open. @param Collection<int, User> $people */
    public function tell(User $actor, TeamTask $task, Collection $people, string $title, string $body): void
    {
        $space = $task->list->space;
        $people = $people->filter(fn (User $person): bool => $person->id !== $actor->id
            && in_array($person->role, [Role::Admin, Role::Employee], true)
            && $this->access->standing($person, $space) !== null);
        if ($people->isEmpty()) {
            return;
        }

        rescue(fn () => Notification::send($people->values(), new TeamTaskNotice([
            'title' => $title,
            'body' => $body,
            'url_path' => "/team/spaces/{$space->id}?task={$task->id}",
            'actor_name' => $actor->name,
            'action_text' => 'Open task',
        ])));
    }
}
