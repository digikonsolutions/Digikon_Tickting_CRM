<?php

namespace App\Services\Ai;

use RuntimeException;

/** No AI is set up. */
class NullQuestionMatcher implements QuestionMatcher
{
    public function ready(): bool
    {
        return false;
    }

    public function match(array $request): WriterReply
    {
        throw new RuntimeException('No question matcher is set up.');
    }
}
