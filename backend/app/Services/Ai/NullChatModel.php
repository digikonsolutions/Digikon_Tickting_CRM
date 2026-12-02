<?php

namespace App\Services\Ai;

use RuntimeException;

/** No AI is set up. */
class NullChatModel implements ChatModel
{
    public function ready(): bool
    {
        return false;
    }

    public function next(string $instructions, array $messages, array $tools): ModelTurn
    {
        throw new RuntimeException('No chat model is set up.');
    }
}
