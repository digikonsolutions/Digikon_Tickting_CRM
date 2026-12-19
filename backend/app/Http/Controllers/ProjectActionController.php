<?php

namespace App\Http\Controllers;

use App\Models\WorkItem;
use App\Services\ProjectNextAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** One click on a project's "Next action". Owners only, their own agency's projects only. */
class ProjectActionController extends Controller
{
    public function store(Request $request, WorkItem $workItem, ProjectNextAction $actions): JsonResponse
    {
        $owner = $request->user();
        abort_unless((int) $workItem->agency_id === (int) $owner->agency_id, 404);
        $data = $request->validate(['action' => ['required', 'in:'.ProjectNextAction::ASK_UPDATE], 'note' => ['sometimes', 'nullable', 'string', 'max:400']]);
        // The note is written by a person: nothing that looks like a password or key goes to a colleague's inbox or email.
        if (filled($data['note'] ?? null) && app(\App\Services\Support\SecretScanner::class)->scan($data['note']) !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['note' => 'The note seems to hold a password or key. Please take it out.']);
        }
        abort_unless(in_array($workItem->status, ['scheduled', 'in_progress'], true), 422, 'This project is no longer open.');
        $workItem->loadMissing('employee');

        $result = match ($data['action']) {
            ProjectNextAction::ASK_UPDATE => $actions->askForUpdate($workItem, $owner, false, $data['note'] ?? null),
        };

        return response()->json($result, $result['applied'] ? 201 : 200);
    }

    /** What needs the owner's decision, and the latest applied actions. */
    public function feed(Request $request, ProjectNextAction $actions): JsonResponse
    {
        $scope = $request->validate(['scope' => ['sometimes', 'in:projects,tickets']])['scope'] ?? 'projects';

        return response()->json($actions->feed((int) $request->user()->agency_id, null, $scope));
    }

    /** Take back an action shortly after applying it. */
    public function undo(Request $request, \App\Models\ProjectAction $action, ProjectNextAction $actions): JsonResponse
    {
        abort_unless((int) $action->agency_id === (int) $request->user()->agency_id, 404);
        $actions->undo($action);

        return response()->json(['undone' => true]);
    }

    /** How each kind of next action is handled for this agency, and whether AI may word the notes. */
    public function automation(Request $request): JsonResponse
    {
        return response()->json($this->automationPayload($request));
    }

    public function updateAutomation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ask_update' => ['sometimes', 'string', 'in:'.implode(',', \App\Services\ProjectAutomation::MODES)],
            'ai_notes' => ['sometimes', 'boolean'],
            'ticket_ask' => ['sometimes', 'string', 'in:'.implode(',', \App\Services\ProjectAutomation::MODES)],
            'ticket_ai_notes' => ['sometimes', 'boolean'],
            'report_schedule' => ['sometimes', 'string', 'in:'.implode(',', \App\Services\ProjectAutomation::REPORTS)],
            'report_to_clients' => ['sometimes', 'boolean'],
        ]);
        \App\Services\ProjectAutomation::save($request->user()->agency, $data);

        return response()->json($this->automationPayload($request));
    }

    /** @return array<string, mixed> */
    private function automationPayload(Request $request): array
    {
        $user = $request->user();

        return [...\App\Services\ProjectAutomation::for($user->agency), 'ai_available' => app(\App\Services\Ai\ProjectAlerts::class)->available($user), 'max_per_run' => \App\Services\ProjectAutomation::MAX_PER_RUN];
    }

    /** The note for "ask for an update", to read and change before sending: AI's if the owner chose it, else the plain one. */
    public function draft(Request $request, WorkItem $workItem, ProjectNextAction $actions): JsonResponse
    {
        $owner = $request->user();
        abort_unless((int) $workItem->agency_id === (int) $owner->agency_id, 404);
        abort_unless(in_array($workItem->status, ['scheduled', 'in_progress'], true), 422, 'This project is no longer open.');

        return response()->json($actions->draftNote($workItem, $owner));
    }
}