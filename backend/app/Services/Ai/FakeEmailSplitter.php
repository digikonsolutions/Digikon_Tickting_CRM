<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/**
 * Stands in for a real AI while the feature is built and tried: plain rules, no network, no cost. A numbered or bulleted
 * list becomes one ticket per item; anything else is one ticket.
 */
class FakeEmailSplitter implements EmailSplitter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function split(array $request): WriterReply
    {
        $lines = preg_split('/\r?\n/', trim($request['email'])) ?: [];
        $items = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(?:[-*•]|\d+[.)])\s+(.{6,})$/u', $line, $found) === 1) {
                $items[] = trim($found[1]);
            }
        }
        $items = $items === [] ? [Str::limit(trim((string) preg_replace('/\s+/', ' ', $request['email'])), 400, '')] : $items;
        $max = (int) $request['max_tickets'];
        $tickets = array_map(fn (string $item): array => [
            'title' => Str::limit(Str::ucfirst(rtrim($item, '.!? ')), 80, ''),
            'description' => "From the client's message: {$item}\n\nFinished when: the request above works and has been checked.",
        ], array_slice($items, 0, $max));

        return new WriterReply(['tickets' => $tickets, 'left_out' => array_map(fn (string $item): string => Str::limit(rtrim($item, '.!? '), 80, ''), array_slice($items, $max))]);
    }
}
