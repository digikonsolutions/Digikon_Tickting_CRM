<?php

namespace App\Http\Controllers;

use App\Services\Assistant\Chat;
use App\Services\Assistant\TurnLog;
use App\Services\UserAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A typed question in the Ask panel, answered by plain rules. No AI is reached from here. */
class ChatController extends Controller
{
    public function __invoke(Request $request, Chat $chat, UserAccountService $accounts, TurnLog $log): JsonResponse
    {
        abort_unless($accounts->canUseAccount($request->user()) && $chat->offeredTo($request->user()), 403, 'Your account cannot use the assistant right now.');
        $data = $request->validate(['message' => ['required', 'string', 'max:'.config('chatbot.max_length')]]);
        $result = $chat->reply($request->user(), $data['message']);

        return response()->json($result + ['turn' => $log->record($request->user(), 'rules', $data['message'], $result)]);
    }
}
