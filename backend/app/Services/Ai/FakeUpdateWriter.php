<?php

namespace App\Services\Ai;

/** Stands in for a real AI while the feature is built and tried: plain rules, no network, no cost. */
class FakeUpdateWriter implements UpdateWriter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(array $request): WriterReply
    {
        $by = fn (string ...$statuses): array => array_column(array_filter($request['tickets'], fn (array $t): bool => in_array($t['status'], $statuses, true)), 'title');
        $done = $by('done');
        $doing = $by('in_progress', 'in_review', 'changes_requested');
        $parts = ["Hello, here is where {$request['project']['title']} stands."];
        if ($done !== []) {
            $parts[] = 'Finished: '.implode(', ', $done).'.';
        }
        if ($doing !== []) {
            $parts[] = 'In progress: '.implode(', ', $doing).'.';
        }
        if (($request['project']['due_date'] ?? null) !== null) {
            $parts[] = 'The planned finish date is '.$request['project']['due_date'].'.';
        }

        return new WriterReply(['text' => implode(' ', $parts)]);
    }
}
