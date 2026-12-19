<?php

namespace App\Services\Ai;

/** Stands in for a real AI while the feature is built and tried: a fixed sentence, no network, no cost. */
class FakeAlertWriter implements AlertWriter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(array $request): WriterReply
    {
        return new WriterReply(['text' => "Quick check-in on \"{$request['project']['title']}\": it is {$request['project']['behind']}. Could you add a short note on where it stands?"]);
    }
}
