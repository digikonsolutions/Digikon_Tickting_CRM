<?php

namespace App\Support;

/** Typed text as plain words, for the rules that read questions and messages. */
final class Words
{
    /** Lower case, no punctuation, no plural "s". @return list<string> */
    public static function of(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $word): string => match (true) {
            mb_strlen($word) > 4 && str_ends_with($word, 'ies') => mb_substr($word, 0, -3).'y',
            mb_strlen($word) > 3 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss') => mb_substr($word, 0, -1),
            default => $word,
        }, $parts);
    }

    /**
     * Whether one of the phrases appears as words in a row.
     *
     * @param  list<string>  $words  from of()
     * @param  list<string>  $phrases
     */
    public static function containsPhrase(array $words, array $phrases): bool
    {
        $said = ' '.implode(' ', $words).' ';
        foreach ($phrases as $phrase) {
            if (str_contains($said, ' '.implode(' ', self::of($phrase)).' ')) {
                return true;
            }
        }

        return false;
    }
}
