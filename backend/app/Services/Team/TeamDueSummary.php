<?php

namespace App\Services\Team;

use App\Models\TeamTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Who has team tasks due today or overdue: the assignees, and the leads of the space. */
class TeamDueSummary
{
    private const NAMED = 3;

    /** @return list<array{user: User, body: string}> only the people with something to hear about */
    public function build(CarbonImmutable $today): array
    {
        $date = $today->toDateString();
        $tasks = TeamTask::query()
            ->where('status', '!=', 'done')
            ->whereDate('due_date', '<=', $date)
            ->whereHas('list', fn ($q) => $q->whereNull('archived_at')->whereHas('space', fn ($s) => $s->whereNull('archived_at')))
            ->with('assignees', 'list')
            ->orderBy('due_date')->orderBy('id')->get();
        if ($tasks->isEmpty()) {
            return [];
        }

        $memberships = DB::table('team_space_members')->get(['team_space_id', 'user_id', 'is_lead']);
        // Nobody leads these spaces, so the admin hears about them instead of the work going quiet.
        $activeLeads = User::query()->where('is_active', true)->whereIn('id', $memberships->where('is_lead', true)->pluck('user_id'))->pluck('id');
        $leaderless = $tasks->map(fn (TeamTask $task): int => $task->list->team_space_id)->unique()
            ->reject(fn (int $spaceId): bool => $memberships->where('team_space_id', $spaceId)->where('is_lead', true)->whereIn('user_id', $activeLeads)->isNotEmpty())->values()->all();

        $ids = $tasks->flatMap(fn (TeamTask $task) => $task->assignees->pluck('id'))->concat($memberships->where('is_lead', true)->pluck('user_id'))->unique();
        $people = User::query()->where('is_active', true)->whereIn('role', ['admin', 'employee'])
            ->where(fn ($q) => $q->whereIn('id', $ids)->when($leaderless !== [], fn ($q) => $q->orWhere('role', 'admin')))
            ->orderBy('id')->get();

        $out = [];
        foreach ($people as $person) {
            $mineSpaces = $memberships->where('user_id', $person->id);
            $led = $mineSpaces->where('is_lead', true)->pluck('team_space_id')->all();
            if ($person->role->value === 'admin') {
                $led = array_values(array_unique([...$led, ...$leaderless]));
            }
            // An employee hears nothing about a space they are no longer in.
            $open = $person->role->value === 'admin' ? null : $mineSpaces->pluck('team_space_id')->all();

            $mine = $tasks->filter(fn (TeamTask $task): bool => $task->assignees->contains('id', $person->id)
                && ($open === null || in_array($task->list->team_space_id, $open, true)));
            $team = $tasks->filter(fn (TeamTask $task): bool => in_array($task->list->team_space_id, $led, true));
            if ($mine->isEmpty() && $team->isEmpty()) {
                continue;
            }

            $parts = [];
            if ($mine->isNotEmpty()) {
                $parts[] = 'Your tasks: '.$this->counts($mine, $date).'.';
            }
            if ($team->isNotEmpty()) {
                $nobody = $team->filter(fn (TeamTask $task): bool => $task->assignees->isEmpty())->count();
                $parts[] = 'In the teams you lead: '.$this->counts($team, $date).($nobody > 0 ? " ({$nobody} with nobody assigned)" : '').'.';
            }
            $parts[] = $this->names($mine->isNotEmpty() ? $mine : $team);
            $out[] = ['user' => $person, 'body' => implode(' ', $parts)];
        }

        return $out;
    }

    /** @param Collection<int, TeamTask> $tasks */
    private function counts(Collection $tasks, string $date): string
    {
        $today = $tasks->filter(fn (TeamTask $task): bool => $task->due_date->toDateString() === $date)->count();
        $late = $tasks->count() - $today;

        return implode(', ', array_filter([$today > 0 ? "{$today} due today" : null, $late > 0 ? "{$late} overdue" : null]));
    }

    /** @param Collection<int, TeamTask> $tasks oldest due date first */
    private function names(Collection $tasks): string
    {
        $named = $tasks->take(self::NAMED)->map(fn (TeamTask $task): string => '"'.$task->title.'"')->implode(', ');
        $more = $tasks->count() - self::NAMED;

        return ($more > 0 ? "{$named} and {$more} more" : $named).'.';
    }
}
