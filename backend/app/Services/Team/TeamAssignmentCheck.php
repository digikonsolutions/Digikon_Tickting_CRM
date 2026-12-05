<?php

namespace App\Services\Team;

use App\Models\EmployeeSkill;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What to think about before giving someone a task: a needed skill their profile does not list, a week that would be
 * over-planned, days off coming up. Advice only; nothing is refused because of it.
 */
class TeamAssignmentCheck
{
    public function __construct(private TeamCapacity $capacity) {}

    /**
     * @param  list<int>  $userIds  the people the task would be on
     * @param  list<string>  $skills
     * @param  list<int>  $spaceIds  the departments whose planned work the person asking may count
     * @return list<array{user_id: int, name: string, warnings: list<string>}> only the people with something to say
     */
    public function for(array $userIds, array $skills, float $estimate, ?int $taskId, array $spaceIds): array
    {
        $people = User::query()->whereIn('id', $userIds)->orderBy('name')->get(['id', 'name']);
        $has = EmployeeSkill::query()->whereIn('user_id', $userIds)->get(['user_id', 'name'])->groupBy('user_id')
            ->map(fn ($rows) => $rows->map(fn (EmployeeSkill $skill): string => mb_strtolower(trim($skill->name)))->flip());
        $planned = DB::table('team_task_assignees as a')->join('team_tasks as t', 't.id', '=', 'a.team_task_id')->join('team_lists as l', 'l.id', '=', 't.team_list_id')
            ->whereIn('a.user_id', $userIds)->whereIn('l.team_space_id', $spaceIds)->whereNull('t.deleted_at')->whereNull('t.parent_id')->whereNull('l.archived_at')->where('t.status', '!=', 'done')
            ->when($taskId !== null, fn ($q) => $q->where('t.id', '!=', $taskId))->groupBy('a.user_id')
            ->selectRaw('a.user_id, sum(coalesce(t.estimate_hours, 0) / (select count(*) from team_task_assignees a2 where a2.team_task_id = t.id)) as hours')
            ->pluck('hours', 'user_id');
        $capacity = $this->capacity->for($userIds);
        $share = $estimate / max(1, count($userIds));

        return $people->map(function (User $person) use ($skills, $has, $planned, $capacity, $share): array {
            $warnings = [];
            $missing = array_values(array_filter($skills, fn (string $skill): bool => ! ($has->get($person->id)?->has(mb_strtolower($skill)) ?? false)));
            if ($missing !== []) {
                $warnings[] = 'Their profile does not list '.implode(', ', $missing).'.';
            }
            $week = $capacity[$person->id];
            $hours = round((float) ($planned[$person->id] ?? 0) + $share, 1);
            if ($hours > $week['capacity']) {
                $warnings[] = "Planned work would be {$hours} h against {$week['capacity']} h they can take on in the next ".TeamCapacity::DAYS.' days.';
            }
            if ($week['days_off'] > 0) {
                $days = (float) $week['days_off'];
                $warnings[] = $days.' '.($days === 1.0 ? 'day' : 'days').' off in the next '.TeamCapacity::DAYS.'.';
            }

            return ['user_id' => $person->id, 'name' => $person->name, 'warnings' => $warnings];
        })->filter(fn (array $row): bool => $row['warnings'] !== [])->values()->all();
    }
}
