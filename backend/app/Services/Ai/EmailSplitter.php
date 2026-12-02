<?php

namespace App\Services\Ai;

/** Reads a pasted client email or message and splits it into the separate pieces of work it asks for. */
interface EmailSplitter
{
    public function ready(): bool;

    /**
     * @param  array{team: string, email: string, max_tickets: int}  $request
     */
    public function split(array $request): WriterReply;
}
