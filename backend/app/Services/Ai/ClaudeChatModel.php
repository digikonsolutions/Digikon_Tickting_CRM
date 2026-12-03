<?php

namespace App\Services\Ai;

/** The assistant's conversation with Claude (see ClaudeRequest). It is sent only what Conversation hands over. */
class ClaudeChatModel implements ChatModel
{
    public function __construct(private ClaudeRequest $claude) {}

    public function ready(): bool
    {
        return $this->claude->ready();
    }

    public function next(string $instructions, array $messages, array $tools): ModelTurn
    {
        return $this->claude->converse($instructions, $messages, $tools, (int) config('ai.chat.max_output_tokens'));
    }
}
