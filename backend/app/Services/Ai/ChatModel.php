<?php

namespace App\Services\Ai;

/** The model behind the assistant's conversation: given what has been said and the tools, its next turn. */
interface ChatModel
{
    public function ready(): bool;

    /**
     * @param  list<array<string, mixed>>  $messages  in the SDK's shape; a turn's "content" is echoed back as given
     * @param  list<array{name: string, description: string, inputSchema: array<string, mixed>}>  $tools
     */
    public function next(string $instructions, array $messages, array $tools): ModelTurn;
}
