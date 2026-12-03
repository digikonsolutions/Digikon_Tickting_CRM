<?php

namespace App\Services\Ai;

/** One turn of the model: what it said, the tools it asked for, and the tokens it used. */
final class ModelTurn
{
    /**
     * @param  list<array{id: string, name: string, input: array<string, mixed>}>  $calls
     * @param  mixed  $content  the turn as it must be sent back in the next request
     */
    public function __construct(
        public readonly string $text,
        public readonly array $calls = [],
        public readonly mixed $content = [],
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {}
}
