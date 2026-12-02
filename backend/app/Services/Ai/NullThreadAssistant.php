<?php

namespace App\Services\Ai;

use RuntimeException;

/** No support copilot is switched on. */
class NullThreadAssistant implements ThreadAssistant
{
    public function ready(): bool
    {
        return false;
    }

    public function assist(array $request): WriterReply
    {
        throw new RuntimeException('No support copilot is switched on.');
    }
}
