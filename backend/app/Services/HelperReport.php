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
    private const PURPOSES = ['ticket_draft' => 'Ticket drafts', 'chat_question' => 'Chat: understanding a message', 'chat_talk' => 'Chat conversation'];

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
            'has_data' => $decided > 0 || $record['drafts']['used'] > 0 || $uses !== [],
        ];
    }
}
