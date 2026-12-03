<?php

namespace App\Services\Ai;

/**
 * Stands in for a real AI while the chat is built and tried: no network, no cost. It picks the choice whose label shares
 * the most longer words with the question, or none.
 */
class FakeQuestionMatcher implements QuestionMatcher
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function match(array $request): WriterReply
    {
        $words = fn (string $text): array => array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $w): bool => mb_strlen($w) > 3
        ));
        $asked = $words($request['question']);
        $best = null;
        $most = 0;
        foreach ($request['choices'] as $key => $label) {
            $shared = count(array_intersect($words($label), $asked));
            if ($shared > $most) {
                [$best, $most] = [$key, $shared];
            }
        }

        return new WriterReply(['question' => $best], 0, 0);
    }
}
