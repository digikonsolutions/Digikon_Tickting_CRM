<?php

namespace App\Http\Controllers;

use App\Services\Ai\Conversation;
use App\Services\Ai\QuestionHelp;
use App\Services\Assistant\Chat;
use App\Services\Assistant\TurnLog;
use App\Services\UserAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Ask Claude to understand this": whether it is offered and how much is left, and one attempt. The only way the chat
 * reaches the AI, and only when the person presses the button.
 */
class ChatAiController extends Controller
{
    public function status(Request $request, QuestionHelp $help, Conversation $conversation, Chat $chat, UserAccountService $accounts): JsonResponse
    {
        $this->ensureUsable($request, $chat, $accounts);
        $available = $help->available($request->user());
        $talk = $conversation->available($request->user());

        // Only counts are read here: asking this never calls the AI. "talk" is the full conversation.
        return response()->json([
            'available' => $available,
            'talk' => $talk,
            'test_mode' => ($available || $talk) && $help->testMode(),
            // Our own staff have no "Ask Claude" button, only the conversation, and their own daily count.
            'usage' => $available || $talk ? $help->allowance($request->user()) : null,
        ]);
    }

    public function ask(Request $request, QuestionHelp $help, Chat $chat, UserAccountService $accounts, TurnLog $log): JsonResponse
    {
        $this->ensureUsable($request, $chat, $accounts);
        $user = $request->user();
        $message = $request->validate(['message' => ['required', 'string', 'max:'.config('chatbot.max_length')]])['message'];
        abort_unless($help->available($user), 404);

        // What the rules already understand is answered for free, whoever pressed what.
        $result = $chat->reply($user, $message);
        $reused = false;
        if (! $result['understood']) {
            $picked = $help->pick($user, $message, $chat->intents($user));
            $reused = $picked['reused'];
            $result = $picked['key'] !== null
                ? $chat->respond($user, $picked['key'], $message)
                : ['understood' => false, 'answer' => null, 'reply' => $picked['message'], 'suggestions' => $chat->starters($user), 'flow' => null];
        }

        $turn = $log->record($user, 'pick', $message, $result, ! $reused);

        return response()->json($result + ['turn' => $turn, 'reused' => $reused, 'test_mode' => $help->testMode(), 'usage' => $help->allowance($user)]);
    }

    private function ensureUsable(Request $request, Chat $chat, UserAccountService $accounts): void
    {
        abort_unless($accounts->canUseAccount($request->user()) && $chat->aiUser($request->user()), 403, 'Your account cannot use the assistant right now.');
    }
}
