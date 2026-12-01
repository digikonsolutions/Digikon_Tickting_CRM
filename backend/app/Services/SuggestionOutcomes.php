<?php

namespace App\Services;

use App\Models\AiUsage;
use App\Models\SuggestionOutcome;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps score for the two kinds of help on the ticket form: the suggested project, and the draft. An offer is noted
 * when it is shown and settled when the ticket is made, so it says how often the first choice was taken and how much of
 * a draft survived. Only ids and the names of changed parts are kept. Recording never gets in the way of the work.
 */
class SuggestionOutcomes
{
    /** The parts of a draft that are compared with the ticket as it was made. */
    public const PARTS = ['title', 'description', 'priority', 'hours', 'checklist'];

    /** A project was offered first. One open offer per person: asking again replaces it. */
    public function offered(User $user, ?int $workItemId): ?int
    {
        if ($workItemId === null || ! $this->ready()) {
            return null;
        }

        return SuggestionOutcome::query()->updateOrCreate(
            ['user_id' => $user->id, 'agency_id' => $user->agency_id, 'ticket_id' => null],
            ['suggested_work_item_id' => $workItemId],
        )->id;
    }

    /**
     * Settles what was offered for a ticket that now exists. Ids that are not this person's offer, or not their
     * agency's draft, are ignored.
     */
    public function made(User $user, Ticket $ticket, WorkItem $project, ?int $suggestionId, ?int $draftId): void
    {
        if (($suggestionId === null && $draftId === null) || ! $this->ready()) {
            return;
        }
        $offer = $suggestionId === null ? null : SuggestionOutcome::query()
            ->whereKey($suggestionId)->where('user_id', $user->id)->where('agency_id', $user->agency_id)->whereNull('ticket_id')->first();
        $usage = $draftId === null ? null : AiUsage::query()
            ->whereKey($draftId)->where('agency_id', $user->agency_id)->where('status', 'ok')->first();
        if ($offer === null && $usage === null) {
            return;
        }
        $row = $offer ?? new SuggestionOutcome(['agency_id' => $user->agency_id, 'user_id' => $user->id]);
        $row->fill([
            'ticket_id' => $ticket->id,
            'project_accepted' => $offer === null ? null : $offer->suggested_work_item_id === $project->id,
            'ai_usage_id' => $usage?->id,
            'draft_changes' => $usage === null ? null : $this->changes((array) $usage->reply, $ticket),
            'decided_at' => now(),
        ])->save();
    }

    /**
     * One agency's score so far.
     *
     * @return array{projects: array{decided: int, accepted: int}, drafts: array{used: int, unchanged: int, changed: array<string, int>}}
     */
    public function record(int $agencyId): array
    {
        $rows = $this->ready()
            ? SuggestionOutcome::query()->where('agency_id', $agencyId)->whereNotNull('decided_at')->get(['project_accepted', 'draft_changes'])
            : collect();
        $drafts = $rows->filter(fn (SuggestionOutcome $r): bool => $r->draft_changes !== null);

        return [
            'projects' => [
                'decided' => $rows->whereNotNull('project_accepted')->count(),
                'accepted' => $rows->where('project_accepted', true)->count(),
            ],
            'drafts' => [
                'used' => $drafts->count(),
                'unchanged' => $drafts->filter(fn (SuggestionOutcome $r): bool => $r->draft_changes === [])->count(),
                'changed' => collect(self::PARTS)->mapWithKeys(fn (string $part): array => [$part => $drafts->filter(fn (SuggestionOutcome $r): bool => in_array($part, $r->draft_changes, true))->count()])->all(),
            ],
        ];
    }

    /** @param  array<string, mixed>  $draft  @return list<string> the parts that differ */
    private function changes(array $draft, Ticket $ticket): array
    {
        $same = fn (?string $a, ?string $b): bool => trim((string) preg_replace('/\r\n?/', "\n", (string) $a)) === trim((string) preg_replace('/\r\n?/', "\n", (string) $b));
        $changed = [];
        if (! $same($draft['title'] ?? null, $ticket->title)) {
            $changed[] = 'title';
        }
        if (! $same($draft['description'] ?? null, $ticket->description)) {
            $changed[] = 'description';
        }
        if (($draft['priority'] ?? null) !== $ticket->priority) {
            $changed[] = 'priority';
        }
        if (isset($draft['estimated_hours']) && abs((float) $draft['estimated_hours'] - (float) $ticket->estimated_hours) > 0.001) {
            $changed[] = 'hours';
        }
        $offered = array_values($draft['checklist'] ?? []);
        if ($offered !== [] && $ticket->checklistItems()->pluck('text')->all() !== $offered) {
            $changed[] = 'checklist';
        }

        return $changed;
    }

    /** Switched on before the database was updated: keep nothing rather than fail. */
    private function ready(): bool
    {
        return Schema::hasTable('suggestion_outcomes');
    }
}
