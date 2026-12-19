<?php

namespace App\Services\Ai;

/**
 * Keeps what an AI writes tied to the facts it was given. Facts are sentences decided by plain rules; the AI may only
 * reword them. A point must name a known fact, may use only that fact's numbers and only the people tokens ([P1], [P2]…)
 * that were sent; anything else is replaced by the fact's own sentence. Used by "Today's brief" and the report summaries.
 */
final class Grounding
{
    /**
     * Swaps every person named by the facts for [P1], [P2]… (longest names first, so "Ann Lee" goes before "Ann").
     *
     * @param  list<array{key: string, severity: string, text: string, people?: list<string>}>  $facts
     * @return array{0: list<array{key: string, severity: string, text: string}>, 1: array<string, string>} the facts as sent, and token => name
     */
    public static function hide(array $facts): array
    {
        $people = [];
        foreach ($facts as $fact) {
            foreach ($fact['people'] ?? [] as $name) {
                $people[$name] ??= '[P'.(count($people) + 1).']';
            }
        }
        uksort($people, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return [
            array_map(fn (array $f): array => ['key' => $f['key'], 'severity' => $f['severity'], 'text' => strtr($f['text'], $people)], $facts),
            array_flip($people),
        ];
    }

    /**
     * @param  array<string, mixed>  $draft  what the AI returned: {headline, points: [{fact, text}]}
     * @param  list<array<string, mixed>>  $facts  the facts as the rules wrote them (with real names)
     * @param  array<string, string>  $people  token => name, from hide()
     * @return array{headline: string|null, points: list<array{fact: string, text: string}>}|null null when nothing usable came back
     */
    public static function check(array $draft, array $facts, array $people, int $maxPoints = 4): ?array
    {
        $byKey = array_column($facts, null, 'key');
        $hiddenByKey = array_column(self::hide($facts)[0], null, 'key');
        $all = array_values(array_unique(array_merge([], ...array_map(fn (array $f): array => self::numbers($f['text']), array_values($hiddenByKey)))));
        $show = fn (string $text): string => strtr($text, $people);
        $clean = fn (mixed $text, int $max): ?string => is_string($text) && trim($text) !== '' && mb_strlen(trim($text)) <= $max ? trim($text) : null;
        $grounded = function (string $text, array $allowed) use ($people): bool {
            preg_match_all('/\[P\d+\]/', $text, $tokens);

            return array_diff(self::numbers($text), $allowed) === [] && array_diff($tokens[0], array_keys($people)) === [];
        };

        $headline = $clean($draft['headline'] ?? null, 200);
        $headline = $headline !== null && $grounded($headline, $all) ? $show($headline) : null;

        $points = [];
        foreach (is_array($draft['points'] ?? null) ? $draft['points'] : [] as $point) {
            $key = is_array($point) ? ($point['fact'] ?? null) : null;
            if (! is_string($key) || ! isset($byKey[$key]) || isset($points[$key])) {
                continue;
            }
            $text = $clean($point['text'] ?? null, 300);
            $points[$key] = $text !== null && $grounded($text, self::numbers($hiddenByKey[$key]['text'])) ? $show($text) : $byKey[$key]['text'];
            if (count($points) === $maxPoints) {
                break;
            }
        }

        return $points === [] ? null : [
            'headline' => $headline,
            'points' => array_map(fn (string $key, string $text): array => ['fact' => $key, 'text' => $text], array_keys($points), $points),
        ];
    }

    /** Every number in a text ("4.5", "1,200" → "1200", "-12" → "12"), leaving out the digits of [P1] tokens. @return list<string> */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/', preg_replace('/\[P\d+\]/', '', $text), $found);

        return array_values(array_unique(array_map(function (string $n): string {
            $n = preg_match('/^\d{1,3}(,\d{3})+$/', $n) ? str_replace(',', '', $n) : $n;

            return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
        }, $found[0])));
    }
}
