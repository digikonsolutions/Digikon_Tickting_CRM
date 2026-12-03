<?php

namespace App\Services\Ai;

use RuntimeException;

/** No email splitter is switched on. */
class NullEmailSplitter implements EmailSplitter
{
    public function ready(): bool
    {
        return false;
    }

    public function split(array $request): WriterReply
    {
        throw new RuntimeException('No email splitter is switched on.');
    }
}
