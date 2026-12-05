<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamAutomation;
use App\Models\TeamField;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamStatus;
use App\Models\TeamTask;
use App\Models\TeamTemplate;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamExtras;
use App\Services\Team\TeamPresenter;
use App\Services\Team\TeamTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** What a department lead (or the admin) sets up for a space, templates, and tasks that wait for other tasks. */
class TeamSetupController extends Controller
{
    private const MAX = 20;

    public function __construct(private TeamAccess $access, private TeamPresenter $presenter, private TeamExtras $extras) {}

    public function addStatus(Request $request, TeamSpace $space): JsonResponse
    {
        $this->requireLead($request, $space);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:30', Rule::unique('team_statuses', 'name')->where('team_space_id', $space->id), Rule::notIn(array_values(TeamTask::STATUSES))],
            'base' => ['required', Rule::in(array_keys(TeamTask::STATUSES))],
            'team_list_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_lists', 'id')->where('team_space_id', $space->id)],
        ]);
        $this->room(TeamStatus::class, $space);
        TeamStatus::create([...$data, 'team_space_id' => $space->id]);

        return $this->setup($request, $space, 201);
    }

    public function deleteStatus(Request $request, TeamStatus $status): JsonResponse
    {
        $space = $this->spaceOf($request, $status->team_space_id);
        DB::transaction(function () use ($status): void {
            // The tasks keep their status and only lose the step's name.
            TeamTask::query()->where('team_status_id', $status->id)->update(['team_status_id' => null]);
            $status->delete();
        });

        return $this->setup($request, $space);
    }

    public function addField(Request $request, TeamSpace $space): JsonResponse
    {
        $this->requireLead($request, $space);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('team_fields', 'name')->where('team_space_id', $space->id)],
            'type' => ['required', Rule::in(array_keys(TeamField::TYPES))],
            'options' => ['nullable', 'array', 'max:30'],
            'options.*' => ['string', 'max:60'],
        ]);
        $options = array_values(array_unique(array_filter(array_map('trim', $data['options'] ?? []), fn (string $o): bool => $o !== '')));
        if ($data['type'] === 'choice' && count($options) < 2) {
            throw ValidationException::withMessages(['options' => 'Give at least two choices.']);
        }
        $this->room(TeamField::class, $space);
        TeamField::create(['team_space_id' => $space->id, 'name' => $data['name'], 'type' => $data['type'], 'options' => $data['type'] === 'choice' ? $options : null]);

        return $this->setup($request, $space, 201);
    }

    public function deleteField(Request $request, TeamField $field): JsonResponse
    {
        $space = $this->spaceOf($request, $field->team_space_id);
        $field->delete();

        return $this->setup($request, $space);
    }

    public function addAutomation(Request $request, TeamSpace $space): JsonResponse
    {
        $this->requireLead($request, $space);
        $data = $request->validate([
            'trigger' => ['required', Rule::in(array_keys(TeamAutomation::TRIGGERS))],
            'action' => ['required', Rule::in(array_keys(TeamAutomation::ACTIONS))],
            'action_value' => ['nullable', 'string', 'max:160', 'required_unless:action,tell_leads'],
        ]);
        $value = trim((string) ($data['action_value'] ?? ''));
        $problem = match ($data['action']) {
            'assign' => $space->members()->where('users.is_active', true)->where('users.id', (int) $value)->exists() ? null : 'Choose a member of this department.',
            'priority' => isset(TeamTask::PRIORITIES[$value]) ? null : 'Choose a priority.',
            'tag' => mb_strlen($value) <= 30 ? null : 'A tag has at most 30 characters.',
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['action_value' => $problem]);
        }
        $this->room(TeamAutomation::class, $space);
        TeamAutomation::create(['team_space_id' => $space->id, 'trigger' => $data['trigger'], 'action' => $data['action'], 'action_value' => $data['action'] === 'tell_leads' ? null : $value]);

        return $this->setup($request, $space, 201);
    }

    public function deleteAutomation(Request $request, TeamAutomation $automation): JsonResponse
    {
        $space = $this->spaceOf($request, $automation->team_space_id);
        $automation->delete();

        return $this->setup($request, $space);
    }

    public function saveTemplate(Request $request, TeamTask $task, TeamTemplates $templates): JsonResponse
    {
        $this->access->enterTask($request->user(), $task);
        $space = $task->list->space;
        $this->requireLead($request, $space);
        abort_if($task->parent_id !== null, 422, 'Save the task itself; its subtasks go with it.');
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('team_templates', 'name')->where('team_space_id', $space->id)]]);
        $this->room(TeamTemplate::class, $space);
        $templates->save($task, $data['name']);

        return $this->setup($request, $space, 201);
    }

    public function deleteTemplate(Request $request, TeamTemplate $template): JsonResponse
    {
        $space = $this->spaceOf($request, $template->team_space_id);
        $template->delete();

        return $this->setup($request, $space);
    }

    public function useTemplate(Request $request, TeamList $list, TeamTemplates $templates): JsonResponse
    {
        $standing = $this->access->enterList($request->user(), $list);
        $this->access->requireOpen($list);
        $data = $request->validate(['template_id' => ['required', 'integer'], 'title' => ['nullable', 'string', 'max:160']]);
        $template = TeamTemplate::query()->where('team_space_id', $list->team_space_id)->find($data['template_id']);
        abort_if($template === null, 404);
        $task = $templates->create($request->user(), $list, $standing, $template, $data['title'] ?? null);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)], 201);
    }

    public function addWait(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->enterWaits($request, $task);
        $data = $request->validate(['task_id' => ['required', 'integer']]);
        // Only a task of the same space, in a list that is in use, can be waited for.
        $other = TeamTask::query()->whereHas('list', fn ($q) => $q->where('team_space_id', $task->list->team_space_id)->whereNull('archived_at'))->find($data['task_id']);
        if ($other === null) {
            throw ValidationException::withMessages(['task_id' => 'Choose a task of this department.']);
        }
        $this->extras->addWait($request->user(), $task, $other);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)], 201);
    }

    public function removeWait(Request $request, TeamTask $task, int $other): JsonResponse
    {
        $standing = $this->enterWaits($request, $task);
        $this->extras->removeWait($request->user(), $task, $other);

        return response()->json(['task' => $this->presenter->detail($request->user(), $task, $standing)]);
    }

    private function enterWaits(Request $request, TeamTask $task): string
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);
        abort_unless($this->access->canChangeStatus($request->user(), $task, $standing), 403, 'You can change this on tasks assigned to you or created by you.');

        return $standing;
    }

    private function requireLead(Request $request, TeamSpace $space): void
    {
        $standing = $this->access->enterSpace($request->user(), $space);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can set up a department.');
        abort_if($space->archived_at !== null, 422, 'This is archived. Restore it before changing it.');
    }

    private function spaceOf(Request $request, int $spaceId): TeamSpace
    {
        $space = TeamSpace::findOrFail($spaceId);
        $this->requireLead($request, $space);

        return $space;
    }

    /** @param class-string<\Illuminate\Database\Eloquent\Model> $model */
    private function room(string $model, TeamSpace $space): void
    {
        abort_if($model::query()->where('team_space_id', $space->id)->count() >= self::MAX, 422, 'A department can have at most '.self::MAX.' of these.');
    }

    private function setup(Request $request, TeamSpace $space, int $code = 200): JsonResponse
    {
        return response()->json(['setup' => $this->presenter->setup($space)], $code);
    }
}
