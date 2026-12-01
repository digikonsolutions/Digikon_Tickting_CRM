<?php

namespace App\Services\Ai;

use LogicException;

/** No AI: the helper is hidden. */
class NullTicketWriter implements TicketWriter
{
    public function ready(): bool
    {
        return false;
    }

    public function write(array $request): WriterReply
    {
        throw new LogicException('No ticket writer is configured.');
    }
}
