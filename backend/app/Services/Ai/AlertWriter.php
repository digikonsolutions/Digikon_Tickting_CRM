<?php

namespace App\Services\Ai;

/** Words the short note sent to an employee about a late project, from the project's real facts. */
interface AlertWriter
{
    public function ready(): bool;

    /**
     * @param  array{team: string, project: array<string, mixed>}  $request
     */
    public function write(array $request): WriterReply;
}
