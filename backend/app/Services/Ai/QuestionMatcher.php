<?php

namespace App\Services\Ai;

/** Picks which preset question a typed one means. Its reply is {"question": key or null}, checked by QuestionHelp. */
interface QuestionMatcher
{
    public function ready(): bool;

    /** @param  array{question: string, choices: array<string, string>}  $request */
    public function match(array $request): WriterReply;
}
