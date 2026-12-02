<?php

namespace App\Services\Ai;

/** Writes a short, client-friendly progress update from a project's real facts, for its owner to read, change and send. */
interface UpdateWriter
{
    public function ready(): bool;

    /**
     * @param  array{team: string, project: array<string, mixed>, tickets: list<array{title: string, status: string}>}  $request
     */
    public function write(array $request): WriterReply;
}
