<?php

namespace App\Services\Ai;

use RuntimeException;

/** No brief writer is switched on: the brief shows the facts as the rules wrote them. */
class NullBriefWriter implements BriefWriter
{
    public function ready(): bool
    {
        return false;
    }

    public function write(array $request): WriterReply
    {
        throw new RuntimeException('No brief writer is switched on.');
    }
}
