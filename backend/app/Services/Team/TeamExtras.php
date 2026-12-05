<?php

namespace App\Services\Team;

use App\Models\TeamField;
use App\Models\TeamStatus;
use App\Models\TeamTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A space's own steps and fields on a task, and tasks that wait for other tasks. */
class TeamExtras
{
    public const MAX_WAITS = 20;

    /**
     * Choosing a step sets its status; choosing a plain status leaves any step.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolveStep(array $data, int $spaceId, ?int $listId = null): array
    {
        if (! empty($data['team_status_id'])) {
            // A step is the whole department's, or belongs to one list and is only for that list's tasks.
            $step = TeamStatus::query()->where('team_space_id', $spaceId)->where(fn ($q) => $q->whereNull('team_list_id')->orWhere('team_list_id', $listId))->find($data['team_status_id']);
            if ($step === null) {
                throw ValidationException::withMessages(['team_status_id' => 'Choose a step of this department or of this list.']);
            }
            $data['team_status_id'] = $step->id;
            $data['status'] = $step->base;
        } elseif (isset($data['status'])) {
            $data['team_status_id'] = null;
        }

        return $data;
    }

    /** A task is not finished while something it waits for is still open. */
    public function requireNothingOpen(TeamTask $task): void
    {
        $open = $task->waitsFor()->where('team_tasks.status', '!=', 'done')->pluck('title');
        if ($open->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => 'This task waits for: '.$open->take(3)->implode(', ').'. Finish that first, or remove the link.']);
        }
    }

    /**
     * Saves the values given for the space's fields; an empty value clears one.
     *
     * @param  array<int|string, mixed>  $values  field id => value
     * @return list<array{field: string, from: string|null, to: string|null}> what changed
     */
    public function saveFields(TeamTask $task, int $spaceId, array $values): array
    {
        $fields = TeamField::query()->where('team_space_id', $spaceId)->get()->keyBy('id');
        $changes = [];
        foreach ($values as $id => $value) {
            $field = $fields->get((int) $id);
            if ($field === null) {
                throw ValidationException::withMessages(['fields' => 'Choose a field of this department.']);
            }
            $value = $this->clean($field, $value);
            $before = $task->fieldValues()->where('team_field_id', $field->id)->value('value');
            if ($value === $before) {
                continue;
            }
            if ($value === null) {
                $task->fieldValues()->where('team_field_id', $field->id)->delete();
            } else {
                $task->fieldValues()->updateOrCreate(['team_field_id' => $field->id], ['value' => $value]);
            }
            $changes[] = ['field' => $field->name, 'from' => $before, 'to' => $value];
        }

        return $changes;
    }

    private function clean(TeamField $field, mixed $value): ?string
    {
        if (! is_scalar($value) && $value !== null) {
            throw ValidationException::withMessages(['fields' => "{$field->name}: enter a single value."]);
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $problem = match (true) {
            mb_strlen($value) > 500 => 'is too long.',
            $field->type === 'number' && ! is_numeric($value) => 'needs a number.',
            $field->type === 'date' && ! (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false) => 'needs a date.',
            $field->type === 'choice' && ! in_array($value, $field->options ?? [], true) => 'has no such choice.',
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['fields' => "{$field->name} {$problem}"]);
        }

        return $value;
    }

    public function addWait(User $actor, TeamTask $task, TeamTask $other): void
    {
        if ($other->id === $task->id) {
            throw ValidationException::withMessages(['task_id' => 'A task cannot wait for itself.']);
        }
        if ($this->leadsTo($other, $task->id)) {
            throw ValidationException::withMessages(['task_id' => 'That task already waits for this one, so neither could ever be finished.']);
        }
        if ($task->waitsFor()->where('team_tasks.id', $other->id)->exists()) {
            return;
        }
        if ($task->waitsFor()->count() >= self::MAX_WAITS) {
            throw ValidationException::withMessages(['task_id' => 'A task can wait for at most '.self::MAX_WAITS.' others.']);
        }
        $task->waitsFor()->attach($other->id);
        $task->events()->create(['user_id' => $actor->id, 'action' => 'wait_added', 'changes' => [['field' => 'Waits for', 'to' => $other->title]]]);
    }

    public function removeWait(User $actor, TeamTask $task, int $otherId): void
    {
        $other = $task->waitsFor()->where('team_tasks.id', $otherId)->first();
        abort_if($other === null, 404);
        $task->waitsFor()->detach($otherId);
        $task->events()->create(['user_id' => $actor->id, 'action' => 'wait_removed', 'changes' => [['field' => 'Waits for', 'from' => $other->title]]]);
    }

    /** Whether $from waits, directly or through others, for the task $target. */
    private function leadsTo(TeamTask $from, int $target): bool
    {
        $seen = [];
        $next = [$from->id];
        while ($next !== []) {
            $next = DB::table('team_dependencies')->whereIn('team_task_id', $next)->pluck('waits_for_id')->map(fn ($id): int => (int) $id)->all();
            if (in_array($target, $next, true)) {
                return true;
            }
            $next = array_values(array_diff($next, $seen));
            $seen = [...$seen, ...$next];
        }

        return false;
    }
}
