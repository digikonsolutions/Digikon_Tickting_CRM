<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\DailySummary;

/**
 * Answers about project and support tickets for agency owners and clients, taken from the daily summary so the chat and
 * the "Today" box always agree, and a client only ever gets their own work.
 */
trait AgencyTicketAnswers
{
    /** @return array<string, mixed> */
    private function todayAnswer(User $user): array
    {
        $summary = app(DailySummary::class)->build($user);

        return [
            'title' => 'What needs attention today',
            'blocks' => $summary['sections'] === [] ? [] : [
                $this->text($summary['headline']),
                ...array_map(fn (array $s): array => $this->summaryList($s), $summary['sections']),
            ],
            'empty_message' => $summary['sections'] === [] ? $summary['headline'] : null,
        ];
    }

    /** One section of the daily summary on its own. @return array<string, mixed> */
    private function sectionAnswer(User $user, string $key, string $title, string $none): array
    {
        $section = collect(app(DailySummary::class)->build($user)['sections'])->firstWhere('key', $key);

        return [
            'title' => $title,
            'blocks' => $section === null ? [] : [$this->summaryList($section)],
            'empty_message' => $section === null ? $none : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private function summaryList(array $section): array
    {
        $shown = count($section['items']);
        $count = $section['count'] > $shown ? "{$shown} of {$section['count']}" : (string) $section['count'];

        return $this->listBlock("{$section['title']} ({$count})", array_map(fn (array $item): array => [
            'title' => ($item['ref'] ? "{$item['ref']} · " : '').$item['title'],
            'subtitle' => $item['detail'],
            'tone' => $section['severity'] === 'info' ? null : $section['severity'],
            'href' => $item['link'],
        ], $section['items']));
    }
}
