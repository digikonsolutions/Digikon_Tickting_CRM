<?php

namespace App\Services\Conversation;

/**
 * Looks for ways of taking a conversation outside the app. Clear contact details are "blocked"; things that only might be
 * one are "held" for the account manager to read first. It works on text only, so it cannot see inside images or files.
 */
class ContactGuard
{
    private const BLOCKED = [
        'email address' => '/[a-z0-9._%+\-]+\s?@\s?[a-z0-9\-]+(?:\.[a-z0-9\-]+)+|mailto:/i',
        'chat or meeting link' => '~\b(?:wa\.me/|api\.whatsapp\.com|chat\.whatsapp\.com|t\.me/|telegram\.me/|m\.me/|join\.skype\.com|skype:|tel:\+?\d|zoom\.us/(?:j|my)/|meet\.google\.com/|teams\.microsoft\.com/l/|teams\.live\.com/meet|calendly\.com/|discord\.gg/)~i',
    ];

    private const HELD = [
        'personal profile link' => '~\b(?:linkedin\.com/in/|instagram\.com/|tiktok\.com/@|facebook\.com/(?!business\b|groups\b))~i',
        'spelled-out address' => '/\b[a-z0-9._\-]+\s*[\(\[]?\s*\bat\b\s*[\)\]]?\s*[a-z0-9\-]+\s*[\(\[]?\s*\bdot\b\s*[\)\]]?\s*(?:com|net|org|pk|co|io)\b/i',
        'spelled-out number' => '/(?:\b(?:zero|oh|one|two|three|four|five|six|seven|eight|nine|double|triple)\b[\s,.\-]*){7,}/i',
        'asking to talk outside the app' => '/\b(?:whats\s?app|telegram|skype|viber|call me|text me|dm me|phone me|ring me|reach me|contact me|message me on|find me on|add me on|follow me on|(?:my|your) (?:personal )?(?:number|cell|mobile|phone|e-?mail|gmail)|personal (?:number|e-?mail))\b/i',
    ];

    /** @return array{level: 'clear'|'held'|'blocked', reasons: list<string>} */
    public function check(?string ...$texts): array
    {
        $text = trim(implode("\n", array_filter($texts, fn (?string $value): bool => filled($value))));
        // Zero-width characters are a cheap way to split a number or address.
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text);
        $blocked = $this->matches(self::BLOCKED, $text);
        $held = $this->matches(self::HELD, $text);

        // Links, dates, times and IP addresses hold long runs of digits that are not phone numbers.
        $numbers = (string) preg_replace([
            '~https?://\S+~i', '/\b\d{4}-\d{2}-\d{2}\b/', '#\b\d{1,2}[/.]\d{1,2}[/.]\d{2,4}\b#', '/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '/\b\d{1,2}:\d{2}\b/',
        ], ' | ', $text);
        preg_match_all('#(?<![\w\#])(?:\+|\()?\d[\d \t().\-_*/]{5,}\d(?![\w])#', $numbers, $found);
        foreach ($found[0] as $candidate) {
            $digits = strlen((string) preg_replace('/\D/', '', $candidate));
            if ($digits >= 9 && $digits <= 15 && preg_match('/^(?:\+|0|\()/', $candidate) === 1) {
                $blocked[] = 'phone number';
            } elseif ($digits >= 10) {
                $held[] = 'long number';
            }
        }

        if ($blocked !== []) {
            return ['level' => 'blocked', 'reasons' => array_values(array_unique($blocked))];
        }

        return ['level' => $held === [] ? 'clear' : 'held', 'reasons' => array_values(array_unique($held))];
    }

    /** @return list<string> */
    private function matches(array $patterns, string $text): array
    {
        return array_keys(array_filter($patterns, fn (string $pattern): bool => preg_match($pattern, $text) === 1));
    }
}
