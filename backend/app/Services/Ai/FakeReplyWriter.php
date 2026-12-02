<?php

namespace App\Services\Ai;

/** Stands in for a real AI while the helper is built and tried: plain rules, no network, no cost. */
class FakeReplyWriter implements ReplyWriter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(array $request): WriterReply
    {
        $last = collect($request['messages'])->last(fn (array $m): bool => $m['from'] === 'client');
        $about = $last === null ? 'your message' : '“'.mb_substr(trim($last['text']), 0, 60).'”';

        return new WriterReply([
            'reply' => "Hello, thank you for {$about}. I have seen it and will come back to you as soon as I can. Could you add a link or a page name if there is one?",
        ]);
    }
}
