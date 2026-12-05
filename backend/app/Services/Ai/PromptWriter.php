<?php

namespace App\Services\Ai;

/**
 * Whatever turns a typed instruction into a fixed-shape answer for the two prompt assistants (EmployeeAssistant and
 * TeamAssistant): a test writer or Claude. It is given only the request they hand over.
 */
interface PromptWriter
{
    /** Whether it can answer at all (a missing key or a driver that is not allowed here means no). */
    public function ready(): bool;

    /**
     * @param  array<string, mixed>  $request  its "task" key says which assistant asks
     * @param  array<string, mixed>  $schema  the shape of the answer
     */
    public function write(string $instructions, array $request, array $schema): WriterReply;
}
