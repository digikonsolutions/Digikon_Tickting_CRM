<?php

namespace App\Services\Ai;

use RuntimeException;

/** No reply writer is switched on. */
class NullReplyWriter implements ReplyWriter
{
    public function ready(): bool
    {
        return false;
    }

    public function write(array $request): WriterReply
    {
        throw new RuntimeException('No reply writer is switched on.');
    }
}
