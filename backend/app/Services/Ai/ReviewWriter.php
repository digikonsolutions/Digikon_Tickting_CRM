<?php

namespace App\Services\Ai;

/** Writes a draft about an employee's scorecard numbers, for a person to review. It never produces the score or any pay advice. */
interface ReviewWriter
{
    public function ready(): bool;

    /**
     * @param  array<string, mixed>  $request  the period, the numbers of each part, the trend
     */
    public function write(array $request): WriterReply;
}