<?php

namespace App\Services\Ai;

/** Stands in for a real AI while the copilot is built and tried: plain rules, no network, no cost. */
class FakeThreadAssistant implements ThreadAssistant
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function assist(array $request): WriterReply
    {
        $messages = $request['messages'];
        $title = (string) ($request['ticket']['title'] ?? 'this ticket');

        if ($request['mode'] === 'summary') {
            $lines = array_map(fn (array $m): string => ($m['from'] === 'agency' ? 'The agency' : 'Support').' wrote: '.mb_substr($m['text'], 0, 80), array_slice($messages, -3));

            return new WriterReply(['text' => "About \"{$title}\". ".count($messages).' message(s) so far. '.implode(' ', $lines)]);
        }
        $last = collect($messages)->last(fn (array $m): bool => $m['from'] === 'agency');

        return new WriterReply(['text' => 'Hello, thank you for your message about '.($last === null ? "\"{$title}\"" : '“'.mb_substr($last['text'], 0, 60).'”').'. We are looking into it. Could you tell us which page or account it is about?']);
    }
}
