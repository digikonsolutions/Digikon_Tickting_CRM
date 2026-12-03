<?php

namespace App\Services\Ai;

/**
 * Whatever writes a ticket draft: a test writer now, a real AI service later. It is given only the request text, the
 * chosen service's name and the list of work types, never people, files or history.
 */
interface TicketWriter
{
    /** Whether it can answer at all (a missing key or a driver that is not allowed here means no). */
    public function ready(): bool;

    /** @param  array{title: string, description: string, service: string|null, work_types: array<string, string>}  $request */
    public function write(array $request): WriterReply;
}
