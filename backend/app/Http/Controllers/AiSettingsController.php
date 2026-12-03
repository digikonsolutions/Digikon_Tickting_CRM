<?php

namespace App\Http\Controllers;

use App\Services\Ai\AiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The owner's own switch for the AI helpers of their agency, and a plain list of what is sent when they are on. The
 * switch only turns them off or back on where the installation offers them: it can never turn on what is not offered.
 */
class AiSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload($request));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $user = $request->user();
        if (! AiAccess::offered($user)) {
            throw ValidationException::withMessages(['enabled' => 'The AI helpers are not available for your agency.']);
        }
        $user->agency->forceFill(['ai_helper_enabled' => (bool) $data['enabled']])->save();

        // The agency on the signed-in user was the one just saved, so the answer already reflects the new setting.
        return response()->json($this->payload($request));
    }

    /** @return array{available: bool, enabled: bool, sent: list<array{what: string, items: list<string>}>, never: list<string>} */
    private function payload(Request $request): array
    {
        $user = $request->user();

        return [
            'available' => AiAccess::offered($user),
            'enabled' => AiAccess::allows($user),
            'sent' => [
                ['what' => 'Ticket drafts', 'items' => ['The title, description and service you typed on the ticket form', 'The kinds of work and their usual hours']],
                ['what' => 'Chat and smart fill', 'items' => [
                    'What you type, and up to 8 earlier lines of the conversation',
                    'The answers already filled in on the open form',
                    'Details looked up for a question, such as ticket titles, names and dates from your own work',
                ]],
            ],
            'never' => [
                'Anything that looks like a password or key',
                'Another agency’s work, or work that is not yours',
                'Attachments and files',
            ],
        ];
    }
}
