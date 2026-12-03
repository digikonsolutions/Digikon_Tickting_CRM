<?php

namespace App\Services\Ai;

/** Writes a draft reply to a client's message for the agency owner to read, change and send. */
interface ReplyWriter
{
    public function ready(): bool;

    /**
     * @param  array{team: string, messages: list<array{from: string, text: string}>}  $request
     */
    public function write(array $request): WriterReply;
}
