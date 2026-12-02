<?php

namespace App\Http\Controllers;

use App\Services\Ai\Conversation;
use App\Services\Ai\QuestionHelp;
use App\Services\Assistant\Chat;
use App\Services\Assistant\TurnLog;
use App\Services\UserAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A typed message while the AI conversation is on. What needs no AI (a greeting, a ticket ID, a preset question typed
 * word for word) is answered free by rules; the rest goes to the model. When it cannot reply, the rules do, so the
 * assistant keeps working.
 */
class TalkController extends Controller
{
    public function __invoke(Request $request, Conversation $conversation, Chat $chat, QuestionHelp $help, UserAccountService $accounts, TurnLog $log): JsonResponse
    {
        $user = $request->user();
        abort_unless($accounts->canUseAccount($user) && $chat->agencyUser($user), 403, 'Your account cannot use the assistant right now.');
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'history' => ['sometimes', 'array', 'max:20'],
            'history.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'history.*.text' => ['required', 'string', 'max:2000'],
            'draft' => ['sometimes', 'nullable', 'array:form,filled'],
            'draft.form' => ['required_with:draft', Rule::in(array_keys(config('assistant_bot.flows')))],
            'draft.filled' => ['sometimes', 'array', 'max:30'],
            'draft.filled.*' => ['nullable', 'string', 'max:10000'],
        ]);
        abort_unless($conversation->available($user), 404);
        $message = trim($data['message']);
        $draft = isset($data['draft']) ? ['form' => $data['draft']['form'], 'filled' => $data['draft']['filled'] ?? []] : null;

        if ($draft === null && $chat->isFree($user, $message)) {
            return $this->respond($user, $help, $log, $message, $chat->reply($user, $message), false);
        }
        $result = $conversation->reply($user, $message, $data['history'] ?? [], $draft);
        if ($result['notice'] !== null) {
            return $this->respond($user, $help, $log, $message, $chat->reply($user, $message), false, $result['notice']);
        }

        return $this->respond($user, $help, $log, $message, [
            'understood' => true, 'answer' => null, 'answers' => $result['answers'], 'reply' => $result['reply'], 'suggestions' => [], 'flow' => $result['flow'],
        ], true);
    }

    /** @param  array<string, mixed>  $result */
    private function respond($user, QuestionHelp $help, TurnLog $log, string $message, array $result, bool $ai, ?string $notice = null): JsonResponse
    {
        return response()->json($result + ['answers' => [], 'ai' => $ai, 'notice' => $notice, 'usage' => $help->allowance($user), 'turn' => $log->record($user, 'talk', $message, $result, $ai)]);
    }
}
