<?php

namespace App\Services\Ai;

/** Stands in for a real AI while the feature is built and tried: plain rules from the numbers, no network, no cost. */
class FakeReviewWriter implements ReviewWriter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(array $request): WriterReply
    {
        $scored = array_values(array_filter($request['parts'], fn (array $p): bool => $p['score'] !== null));
        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $strengths = array_map(fn (array $p): string => "{$p['label']} was {$p['score']} out of 100 ({$p['detail']})", array_slice($scored, 0, 2));
        $weak = array_values(array_filter(array_reverse($scored), fn (array $p): bool => $p['score'] < 75));
        $concerns = array_map(fn (array $p): string => "{$p['label']} was {$p['score']} out of 100 ({$p['detail']})", array_slice($weak, 0, 2));

        return new WriterReply([
            'strengths' => $strengths,
            'concerns' => $concerns,
            'suggestions' => $weak === [] ? [] : ["Talk about how to lift {$weak[0]['label']} next month."],
            'questions' => ['What got in the way this month, and what would help?'],
        ]);
    }
}