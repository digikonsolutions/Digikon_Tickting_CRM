<?php

namespace App\Services\Ai;

use RuntimeException;

/** No AI service is set up. */
class NullPromptWriter implements PromptWriter
{
    public function ready(): bool
    {
        return false;
    }

    public function write(string $instructions, array $request, array $schema): WriterReply
    {
        throw new RuntimeException('No AI writer is set up.');
    }
}
