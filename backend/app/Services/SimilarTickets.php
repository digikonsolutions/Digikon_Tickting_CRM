<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;

/**
 * "This may already be asked": open project tickets that say nearly the same as a ticket being written. Plain word
 * matching, no AI, nothing is sent anywhere and nothing is saved. An owner reads the agency's own tickets; a client only
 * their own (those they opened and those of their projects).
 */
class SimilarTickets
{
    private const FINISHED = ['done', 'cancelled'];

    private const OPEN_PROJECTS = ['scheduled', 'in_progress'];

    /**
     * @return list<array{key: string|null, title: string, status: string, link: string, shared: list<string>}>
     */
    public function find(User $user, string $title, ?string $description = null): array
    {
        $words = $this->words($title.' '.$description);
        $need = max(1, (int) config('ticket_suggestions.similar.min_shared'));
        if (count($words) < $need) {
            return [];
        }

        $tickets = Ticket::query()->with('agency')->whereNull('type')->where('agency_id', $user->agency_id)
            ->whereNotIn('status', self::FINISHED)
            ->whereHas('workItem', fn ($q) => $q->where('agency_id', $user->agency_id)->whereIn('status', self::OPEN_PROJECTS))
            ->when($user->role === Role::AgencyClient, fn ($q) => $q->where(fn ($own) => $own->where('created_by', $user->id)
                ->orWhereHas('workItem', fn ($w) => $w->where('client_id', $user->id))))
            ->latest('id')->limit((int) config('ticket_suggestions.similar.look_at'))->get();

        return $this->rank($tickets, $words, $need, fn (Ticket $t): string => $t->key ? "/tickets/{$t->key}" : "/agency/projects/{$t->work_item_id}");
    }

    /**
     * Open support tickets of the same agency that may already say the same, so a second one is not sent. An owner reads the
     * agency's own; a client only the ones they opened. Plain word matching.
     *
     * @return list<array{key: string|null, title: string, status: string, link: string, shared: list<string>}>
     */
    public function findSupport(User $user, string $title, ?string $description = null): array
    {
        $words = $this->words($title.' '.$description);
        $need = max(1, (int) config('ticket_suggestions.similar.min_shared'));
        if (count($words) < $need) {
            return [];
        }
        $tickets = Ticket::query()->where('agency_id', $user->agency_id)->whereNotNull('type')->whereNotNull('ref')
            ->whereNotIn('status', ['resolved', 'closed', 'rejected', 'cancelled'])
            ->when($user->role === Role::AgencyClient, fn ($q) => $q->where(fn ($own) => $own->where('created_by', $user->id)->orWhere('submitted_by_id', $user->id)))
            ->latest('id')->limit((int) config('ticket_suggestions.similar.look_at'))->get();

        return $this->rank($tickets, $words, $need, fn (Ticket $t): string => "/agency/support/{$t->ref}", true);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Ticket>  $tickets
     * @param  list<string>  $words
     * @return list<array{key: string|null, title: string, status: string, link: string, shared: list<string>}>
     */
    private function rank($tickets, array $words, int $need, \Closure $link, bool $support = false): array
    {
        $found = [];
        foreach ($tickets as $ticket) {
            $theirs = $this->words($ticket->title.' '.$ticket->description);
            $shared = array_values(array_intersect($words, $theirs));
            // Enough words in common, and they make up most of the shorter text: a long ticket that merely mentions
            // a word is not a repeat.
            if (count($shared) >= $need && count($shared) / min(count($words), count($theirs)) >= (float) config('ticket_suggestions.similar.share')) {
                $found[] = ['score' => count($shared) / max(count($words), count($theirs)), 'row' => [
                    'key' => $support ? $ticket->ref : $ticket->key, 'title' => $ticket->title, 'status' => $ticket->status,
                    'link' => $link($ticket),
                    'shared' => array_slice($shared, 0, 5),
                ]];
            }
        }
        usort($found, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(fn (array $item): array => $item['row'], array_slice($found, 0, (int) config('ticket_suggestions.similar.limit')));
    }

    /** The telling words of a text, each once, in lower case. @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $matches);

        return array_values(array_diff(array_unique($matches[0]), config('ticket_suggestions.ignored_words', [])));
    }
}
