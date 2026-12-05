<?php

namespace App\Services\Team;

use App\Models\TeamList;
use App\Models\TeamTask;
use App\Models\TeamTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Saving a task as a template, and starting new tasks from one. */
class TeamTemplates
{
    public function __construct(private TeamTasks $tasks) {}

    public function save(TeamTask $task, string $name): TeamTemplate
    {
        $task->load('tags', 'checklist', 'subtasks.checklist');

        return TeamTemplate::create([
            'team_space_id' => $task->list->team_space_id,
            'name' => $name,
            'data' => [
                ...$this->snapshot($task),
                'tags' => $task->tags->pluck('name')->all(),
                'subtasks' => $task->subtasks->map(fn (TeamTask $sub): array => $this->snapshot($sub))->all(),
            ],
        ]);
    }

    /** The new task has nobody on it and no dates: those are decided for each use. */
    public function create(User $actor, TeamList $list, string $standing, TeamTemplate $template, ?string $title): TeamTask
    {
        $data = $template->data;

        return DB::transaction(function () use ($actor, $list, $standing, $data, $title): TeamTask {
            $task = $this->tasks->create($actor, $list, $standing, [...$this->fields($data), 'title' => $title ?: $data['title'], 'tags' => $data['tags'] ?? []]);
            $this->checklist($task, $data['checklist'] ?? []);
            foreach ($data['subtasks'] ?? [] as $row) {
                $this->checklist($this->tasks->create($actor, $list, $standing, [...$this->fields($row), 'title' => $row['title']], $task), $row['checklist'] ?? []);
            }

            return $task;
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(TeamTask $task): array
    {
        return [
            ...$task->only(['title', 'description', 'acceptance_criteria', 'required_skills', 'team_kind_id', 'priority', 'estimate_hours']),
            'checklist' => $task->checklist->pluck('title')->all(),
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function fields(array $row): array
    {
        $kind = $row['team_kind_id'] ?? null;

        return [
            'description' => $row['description'] ?? null,
            'acceptance_criteria' => $row['acceptance_criteria'] ?? null,
            'required_skills' => $row['required_skills'] ?? null,
            // A kind of work removed since the template was saved is simply left out.
            'team_kind_id' => $kind !== null && \App\Models\TeamKind::query()->whereKey($kind)->exists() ? $kind : null,
            'priority' => $row['priority'] ?? 'normal',
            'estimate_hours' => $row['estimate_hours'] ?? null,
        ];
    }

    /** @param list<string> $titles */
    private function checklist(TeamTask $task, array $titles): void
    {
        foreach ($titles as $title) {
            $task->checklist()->create(['title' => $title]);
        }
    }
}
