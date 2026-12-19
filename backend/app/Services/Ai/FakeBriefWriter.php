<?php

namespace App\Services\Ai;

/** Stands in for a real AI while the brief is built and tried: plain rules, no network, no cost. */
class FakeBriefWriter implements BriefWriter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(array $request): WriterReply
    {
        $facts = array_slice($request['facts'], 0, 4);
        $urgent = count(array_filter($facts, fn (array $f): bool => $f['severity'] === 'danger'));

        return new WriterReply([
            'headline' => $urgent > 0 ? 'Start with the urgent items below.' : 'A calm day: here is what to keep an eye on.',
            'points' => array_map(fn (array $f): array => ['fact' => $f['key'], 'text' => 'Note: '.$f['text']], $facts),
        ]);
    }
}
