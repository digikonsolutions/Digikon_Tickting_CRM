<?php

namespace App\Services\Ai;

use RuntimeException;

/** No update writer is switched on. */
class NullUpdateWriter implements UpdateWriter
{
    public function ready(): bool
    {
        return false;
    }

    public function write(array $request): WriterReply
    {
        throw new RuntimeException('No update writer is switched on.');
    }
}
