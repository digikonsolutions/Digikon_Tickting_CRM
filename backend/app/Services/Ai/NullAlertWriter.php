<?php

namespace App\Services\Ai;

use RuntimeException;

/** No alert writer is switched on. */
class NullAlertWriter implements AlertWriter
{
    public function ready(): bool
    {
        return false;
    }

    public function write(array $request): WriterReply
    {
        throw new RuntimeException('No alert writer is switched on.');
    }
}
