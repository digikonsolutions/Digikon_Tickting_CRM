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
        'blocked_reason' => 'Blocked reason', 'team_list_id' => 'List',
    ];

    public function __construct(private TeamAccess $access, private TimeTracker $time) {}

    /** @param array<string, mixed> $data validated task fields, optionally with assignee_ids */
    public function create(User $actor, TeamList $list, string $standing, array $data, ?TeamTask $parent = null): TeamTask
    {
        $ids = $this->ids($data['assignee_ids'] ?? []);
        $this->checkAssignees($actor, $list, $standing, [], $ids);
        $data = $this->settle(new TeamTask, $data);

        $task = DB::transaction(function () use ($actor, $list, $data, $ids, $parent): TeamTask {
            $task = TeamTask::create([
                ...collect($data)->only(array_keys(self::LABELS))->all(),
                'completed_at' => $data['status'] === 'done' ? now() : null,
                'team_list_id' => $list->id,
                'parent_id' => $parent?->id,
                'created_by_id' => $actor->id,
            ]);
            $task->assignees()->sync($ids);
            $this->setTags($task, $list->team_space_id, $data['tags'] ?? []);
            $task->events()->create(['user_id' => $actor->id, 'action' => 'created']);
            $parent?->events()->create(['user_id' => $actor->id, 'action' => 'subtask_added', 'changes' => [['field' => 'Subtask', 'to' => $task->title]]]);

            return $task;
        });

        $task->load('assignees', 'list.space');
        $this->tellAssigned($actor, $task, $ids);
        $this->tellStatus($actor, $task);

        return $task;
    }

    /** @param array<string, mixed> $data only the fields being changed */
    public function update(User $actor, TeamTask $task, string $standing, array $data): TeamTask
    {
        $task->loadMissing('assignees', 'list.space');
        $before = $task->assignees->pluck('id')->all();
        $after = array_key_exists('assignee_ids', $data) ? $this->ids($data['assignee_ids']) : $before;
        $this->checkAssignees($actor, $task->list, $standing, $before, $after);

        $statusMoves = isset($data['status']) && $data['status'] !== $task->status;
        $reasonMoves = array_key_exists('blocked_reason', $data) && trim((string) $data['blocked_reason']) !== (string) $task->blocked_reason;
        abort_if(($statusMoves || $reasonMoves) && ! $this->access->canChangeStatus($actor, $task, $standing), 403, 'You can change the status of tasks assigned to you or created by you.');

        if (isset($data['team_list_id']) && (int) $data['team_list_id'] !== $task->team_list_id) {
            abort_if($task->parent_id !== null, 422, 'A subtask stays with its task.');
            $target = TeamList::find($data['team_list_id']);
            if ($target === null || $target->team_space_id !== $task->list->team_space_id || $target->archived_at !== null) {
                throw ValidationException::withMessages(['team_list_id' => 'Choose a list of this space.']);
            }
        }

        $data = $this->settle($task, $data);
        $oldStatus = $task->status;

        DB::transaction(function () use ($actor, $task, $data, $before, $after): void {
            $task->fill(collect($data)->only(array_keys(self::LABELS))->all());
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
            if (array_key_exists('tags', $data)) {
                $tags = $this->setTags($task, $task->list->team_space_id, $data['tags']);
                if ($tags !== null) {
                    $changes[] = ['field' => 'Tags', ...$tags];
                }
            }
            if ($changes !== []) {
                $task->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => $changes]);
            }
            // A finished task stops every timer on it; someone taken off it stops theirs.
            if (isset($data['status']) && $task->status === 'done') {
                $this->time->stopForTeamTasks([$task->id], 'task_done');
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
        }

        return $task;
    }

    /** Takes people who left a space off its tasks, and says so in each task's history. @param list<int> $userIds */
    public function release(User $actor, int $spaceId, array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $tasks = TeamTask::query()
            ->whereHas('list', fn ($q) => $q->where('team_space_id', $spaceId))
            ->whereHas('assignees', fn ($q) => $q->whereIn('users.id', $userIds))
            ->with('assignees')->get();

        foreach ($tasks as $task) {
            $before = $task->assignees->pluck('id')->all();
            $after = array_values(array_diff($before, $userIds));
            $task->assignees()->sync($after);
            $task->events()->create(['user_id' => $actor->id, 'action' => 'changed', 'changes' => [['field' => 'Assignees', 'from' => $this->names($before), 'to' => $this->names($after)]]]);
        }
        $this->time->stopForTeamTasks($tasks->pluck('id'), 'unassigned', $userIds);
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

        if ($task->exists && $status !== $task->status) {
            $task->completed_at = $status === 'done' ? now() : null;
        }

        return $data;
    }

    /** @param list<int> $before @param list<int> $after */
    private function checkAssignees(User $actor, TeamList $list, string $standing, array $before, array $after): void
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if (! $this->access->leads($standing)) {
            abort_if(array_diff([...$added, ...$removed], [$actor->id]) !== [], 403, 'You can only assign or unassign yourself.');
        }
        if ($added === []) {
            return;
        }
        $allowed = $list->space->members()->where('users.is_active', true)->pluck('users.id')->all();
        if (array_diff($added, $allowed) !== []) {
            throw ValidationException::withMessages(['assignee_ids' => 'Only members of this space can be assigned.']);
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
            $changes[$label] = $key === 'description'
                ? ['field' => $label]
                : ['field' => $label, 'from' => $this->shown($key, $task->getOriginal($key)), 'to' => $this->shown($key, $task->getAttribute($key))];
        }

        return $changes;
    }

    private function shown(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($key) {
            'status' => TeamTask::STATUSES[$value] ?? (string) $value,
            'priority' => TeamTask::PRIORITIES[$value] ?? (string) $value,
            'team_kind_id' => TeamKind::find($value)?->name,
            'team_list_id' => TeamList::find($value)?->name,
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
            $this->tell($actor, $task, $leads, 'A task is ready for review', "{$actor->name} moved \"{$task->title}\" to In review.");
        }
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
