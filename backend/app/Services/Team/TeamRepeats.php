<?php

namespace App\Services\Team;

use App\Models\TeamTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Recurring team tasks. The repeat setting sits on the newest task of a series. The next one is made when that task is
 * finished, or the morning after it was due, and takes the setting over, so a series never makes the same task twice.
 */
class TeamRepeats
{
    /** The date a task is due after the one due on $due, never before $today. */
    public function nextDue(CarbonImmutable $due, string $every, ?int $monthDay, CarbonImmutable $today): CarbonImmutable
    {
        $next = $this->step($due, $every, $monthDay ?? $due->day);
        // Dates missed while nothing ran are skipped, not made one by one.
        while ($next->lessThan($today)) {
            $next = $this->step($next, $every, $monthDay ?? $due->day);
        }

        return $next;
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(config('support.timezone'))->toDateString());
    }

    /** Makes the next task of the series. Null: this task does not repeat (any more). */
    public function makeNext(TeamTask $task, ?User $actor = null): ?TeamTask
    {
        $next = DB::transaction(function () use ($task, $actor): ?TeamTask {
            $from = TeamTask::query()->lockForUpdate()->find($task->id);
            if ($from === null || $from->repeat_every === null || $from->due_date === null || $from->parent_id !== null) {
                return null;
            }
            $from->load('list.space', 'assignees', 'tags', 'checklist', 'fieldValues', 'subtasks.assignees', 'subtasks.tags', 'subtasks.checklist', 'subtasks.fieldValues');
            $members = $from->list->space->members()->where('users.is_active', true)->pluck('users.id')->all();

            $oldDue = CarbonImmutable::parse($from->due_date->toDateString());
            $due = $this->nextDue($oldDue, $from->repeat_every, $from->repeat_day, $this->today());
            $days = (int) round($oldDue->diffInDays($due));

            $copy = $this->copy($from, $members, $days, null);
            $copy->update(['due_date' => $due->toDateString(), 'repeat_every' => $from->repeat_every, 'repeat_day' => $from->repeat_day]);
            foreach ($from->subtasks as $sub) {
                $this->copy($sub, $members, $days, $copy);
            }

            $from->update(['repeat_every' => null, 'repeat_day' => null]);
            $from->events()->create(['user_id' => $actor?->id, 'action' => 'next_made', 'changes' => [['field' => 'Next one due', 'to' => $due->toDateString()]]]);
            $copy->events()->create(['user_id' => $actor?->id, 'action' => 'repeated', 'changes' => [['field' => 'Copied from the one due', 'to' => $oldDue->toDateString()]]]);

            return $copy;
        });

        if ($next !== null) {
            $task->forceFill(['repeat_every' => null, 'repeat_day' => null])->syncOriginalAttributes(['repeat_every', 'repeat_day']);
        }

        return $next;
    }

    /**
     * A fresh, not started copy: no time, comments or files. People who have left the space are not put on it.
     *
     * @param  list<int>  $members
     */
    private function copy(TeamTask $from, array $members, int $days, ?TeamTask $parent): TeamTask
    {
        $moved = fn (?\DateTimeInterface $date): ?string => $date === null ? null : CarbonImmutable::parse($date->format('Y-m-d'))->addDays($days)->toDateString();

        $copy = TeamTask::create([
            ...$from->only(['team_list_id', 'title', 'description', 'team_kind_id', 'priority', 'estimate_hours', 'created_by_id', 'acceptance_criteria', 'required_skills']),
            'reviewer_id' => in_array($from->reviewer_id, $members, true) || $from->reviewer?->role === \App\Enums\Role::Admin ? $from->reviewer_id : null,
            'parent_id' => $parent?->id,
            'status' => 'todo',
            'start_date' => $moved($from->start_date),
            'due_date' => $moved($from->due_date),
        ]);
        $copy->assignees()->sync($from->assignees->pluck('id')->intersect($members)->values()->all());
        $copy->tags()->sync($from->tags->pluck('id')->all());
        foreach ($from->checklist as $item) {
            $copy->checklist()->create(['title' => $item->title]);
        }
        foreach ($from->fieldValues as $value) {
            $copy->fieldValues()->create($value->only(['team_field_id', 'value']));
        }

        return $copy;
    }

    private function step(CarbonImmutable $date, string $every, int $monthDay): CarbonImmutable
    {
        if ($every === 'daily') {
            $days = array_map('intval', (array) config('support.hours.days')) ?: [1, 2, 3, 4, 5];
            do {
                $date = $date->addDay();
            } while (! in_array($date->dayOfWeekIso, $days, true));

            return $date;
        }
        if ($every === 'monthly') {
            $date = $date->addMonthNoOverflow();

            return $date->setDay(min($monthDay, $date->daysInMonth));
        }

        return $date->addWeeks($every === 'two_weeks' ? 2 : 1);
    }
}
