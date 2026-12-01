<?php

namespace App\Services\Ai;

/** What came back from a TicketWriter, not yet checked, with the tokens it used. */
final class WriterReply
{
    /** @param  array<string, mixed>  $draft */
    public function __construct(public readonly array $draft, public readonly int $inputTokens = 0, public readonly int $outputTokens = 0) {}
}
