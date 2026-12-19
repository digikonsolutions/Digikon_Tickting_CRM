<?php

namespace App\Services;

use App\Models\AiUsage;
use Carbon\CarbonImmutable;

/**
 * How the helpers have done for one agency, from what was written down: how often the first suggested project was taken,
 * how much of a draft was kept, and how often the AI could answer. Counts only: no names, text or money. Read only.
 */
class HelperReport
{
    private const PURPOSES = ['ticket_draft' => 'Ticket drafts', 'chat_question' => 'Chat: understanding a message', 'chat_talk' => 'Chat conversation', 'desk_reply' => 'Suggested replies', 'agency_brief' => "Today's brief", 'report_summary' => 'Report summaries', 'client_report' => 'Client report summaries', 'project_report' => 'Project report summaries'];

    public function __construct(private SuggestionOutcomes $outcomes) {}

    /**
     * @return array{days: int, projects: array{decided: int, accepted: int, rate: int|null}, drafts: array{used: int, unchanged: int, changed: array<string, int>}, uses: list<array{label: string, ok: int, failed: int}>, has_data: bool}
     */
    public function forAgency(int $agencyId, int $days = 30): array
    {
        $record = $this->outcomes->record($agencyId);
        $decided = $record['projects']['decided'];
        $rows = AiUsage::query()->where('agency_id', $agencyId)->where('created_at', '>=', CarbonImmutable::now()->subDays($days))
            ->whereIn('purpose', array_keys(self::PURPOSES))->selectRaw('purpose, status, COUNT(*) AS n')->groupBy('purpose', 'status')->get();
        $uses = [];
        foreach (self::PURPOSES as $purpose => $label) {
            $mine = $rows->where('purpose', $purpose);
            $ok = (int) $mine->where('status', 'ok')->sum('n');
            $failed = (int) $mine->where('status', 'failed')->sum('n');
            if ($ok + $failed > 0) {
                $uses[] = ['label' => $label, 'ok' => $ok, 'failed' => $failed];
            }
        }

        return [
            'days' => $days,
            'projects' => $record['projects'] + ['rate' => $decided > 0 ? (int) round($record['projects']['accepted'] / $decided * 100) : null],
            'drafts' => $record['drafts'],
            'uses' => $uses,
            'saved' => $this->saved($record['drafts']['used'], $rows),
            'has_data' => $decided > 0 || $record['drafts']['used'] > 0 || $uses !== [],
        ];
    }

    /**
     * An honest estimate of time saved, with the assumption behind each part shown. A draft counts when a ticket was made
     * from it; a suggested reply or an answered chat message counts when it worked. Nothing here is measured, so it says "about".
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\AiUsage>  $rows
     * @return array{minutes: int, parts: list<array{label: string, count: int, each: int}>}
     */
    private function saved(int $draftsUsed, $rows): array
    {
        $minutes = (array) config('ai.value.minutes');
        $ok = fn (string $purpose): int => (int) $rows->where('purpose', $purpose)->where('status', 'ok')->sum('n');
        $parts = array_values(array_filter([
            ['label' => 'ticket drafts used', 'count' => $draftsUsed, 'each' => (int) ($minutes['ticket_draft_used'] ?? 0)],
            ['label' => 'replies suggested', 'count' => $ok('desk_reply'), 'each' => (int) ($minutes['reply_suggested'] ?? 0)],
            ['label' => 'chat answers and filled forms', 'count' => $ok('chat_talk') + $ok('chat_question'), 'each' => (int) ($minutes['chat_answer'] ?? 0)],
        ], fn (array $part): bool => $part['count'] > 0 && $part['each'] > 0));

        return ['minutes' => (int) array_sum(array_map(fn (array $p): int => $p['count'] * $p['each'], $parts)), 'parts' => $parts];
    }
}
