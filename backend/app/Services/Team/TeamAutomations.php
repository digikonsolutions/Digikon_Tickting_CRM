<?php

namespace App\Services\Team;

use App\Models\TeamAutomation;
use App\Models\TeamTask;
use App\Models\User;

/**
 * Runs a space's rules after a person creates or moves a task. What a rule changes never sets off another rule,
 * so rules cannot go round in circles.
 */
class TeamAutomations
{
    /** @param  callable(TeamTask, \Illuminate\Support\Collection<int, User>, string, string): void  $tell */
    public function run(TeamTask $task, string $trigger, ?User $actor, callable $tell): void
    {
        $task->loadMissing('list.space');
        $rules = TeamAutomation::query()->where('team_space_id', $task->list->team_space_id)->where('trigger', $trigger)->orderBy('id')->get();

        foreach ($rules as $rule) {
            $done = $this->apply($rule, $task, $tell);
            if ($done !== null) {
                $task->events()->create(['user_id' => $actor?->id, 'action' => 'automation', 'changes' => [['field' => 'Rule', 'to' => $done]]]);
            }
        }
        if ($rules->isNotEmpty()) {
            $task->unsetRelation('assignees')->load('assignees');
        }
    }

    /** @return string|null what was done; null: there was nothing to do */
    private function apply(TeamAutomation $rule, TeamTask $task, callable $tell): ?string
    {
        $space = $task->list->space;
        $value = (string) $rule->action_value;

        switch ($rule->action) {
            case 'assign':
                $person = $space->members()->where('users.is_active', true)->where('users.id', (int) $value)->first();
                if ($person === null || $task->assignees()->where('users.id', $person->id)->exists()) {
                    return null;
                }
                $task->assignees()->attach($person->id);
                $tell($task, collect([$person]), 'You were assigned a task', "A rule of {$space->name} put you on \"{$task->title}\".");

                return "assigned {$person->name}";
            case 'priority':
                if ($task->priority === $value) {
                    return null;
                }
                $task->update(['priority' => $value]);

                return 'set the priority to '.(TeamTask::PRIORITIES[$value] ?? $value);
            case 'tag':
                if ($task->tags()->whereRaw('lower(name) = ?', [mb_strtolower($value)])->exists() || $task->tags()->count() >= 10) {
                    return null;
                }
                $tag = \App\Models\TeamTag::query()->where('team_space_id', $space->id)->whereRaw('lower(name) = ?', [mb_strtolower($value)])->first()
                    ?? \App\Models\TeamTag::create(['team_space_id' => $space->id, 'name' => $value]);
                $task->tags()->attach($tag->id);

                return "added the tag {$tag->name}";
            case 'checklist':
                if ($task->checklist()->where('title', $value)->exists() || $task->checklist()->count() >= TeamCollaboration::MAX_CHECKLIST) {
                    return null;
                }
                $task->checklist()->create(['title' => $value]);

                return "added “{$value}” to the checklist";
            case 'tell_leads':
                $tell($task, $space->members()->wherePivot('is_lead', true)->get(), 'A rule wants your attention', "\"{$task->title}\": ".(TeamAutomation::TRIGGERS[$rule->trigger] ?? $rule->trigger).'.');

                return 'told the department leads';
        }

        return null;
    }
}
