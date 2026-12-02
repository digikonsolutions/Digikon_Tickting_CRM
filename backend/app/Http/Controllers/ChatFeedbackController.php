<?php

namespace App\Http\Controllers;

use App\Models\AssistantTurn;
use App\Services\Support\SecretScanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A thumbs up or down on one answer, from the person who got it. Clicking the same thumb again takes it back. */
class ChatFeedbackController extends Controller
{
    public function __invoke(Request $request, AssistantTurn $turn, SecretScanner $secrets): JsonResponse
    {
        abort_unless($turn->user_id === $request->user()->id, 404);
        $data = $request->validate([
            'rating' => ['required', Rule::in(['up', 'down', 'none'])],
            'comment' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);
        $comment = $data['comment'] ?? null;
        if ($comment !== null && $secrets->scan($comment) !== []) {
            $comment = null;
        }
        $none = $data['rating'] === 'none';
        $turn->update([
            'rating' => $none ? null : $data['rating'],
            'comment' => $none ? null : $comment,
            'rated_at' => $none ? null : now(),
        ]);

        return response()->json(['rating' => $turn->rating]);
    }
}
