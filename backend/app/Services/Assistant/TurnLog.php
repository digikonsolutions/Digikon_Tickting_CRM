<?php

namespace App\Services\Assistant;

use App\Models\AssistantTurn;
use App\Models\User;
use App\Services\Support\SecretScanner;

/** Keeps a short record of each typed message and its answer, so the weak ones can be found. Never stores a secret. */
class TurnLog
{
    public function __construct(private SecretScanner $secrets) {}

    /**
     * @param  array<string, mixed>  $result  what the chat returned
     * @return int|null the turn's id, or null when logging failed (the answer is never held back for it)
     */
    public function record(User $user, string $channel, string $message, array $result, bool $usedAi = false): ?int
    {
        try {
            $title = $result['answer']['title'] ?? $result['answers'][0]['title'] ?? null;

            return AssistantTurn::create([
                'user_id' => $user->id,
                'agency_id' => $user->agency_id,
                'role' => $user->role->value,
                'channel' => $channel,
                'message' => $this->secrets->scan($message) === [] ? mb_substr(trim($message), 0, 300) : null,
                'understood' => (bool) ($result['understood'] ?? false),
                'used_ai' => $usedAi,
                'answer_title' => is_string($title) ? mb_substr($title, 0, 150) : null,
            ])->id;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
