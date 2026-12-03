<?php

namespace App\Services\AwayDesk;

use App\Models\DeskThread;
use App\Models\User;
use App\Services\Support\SecretScanner;
use App\Services\Support\SupportTicketService;
use Illuminate\Validation\ValidationException;

/**
 * "Ask support about this": the owner turns a client's conversation into a support ticket of their own agency. The owner
 * reads and changes it first and presses Send; the client never sees the ticket or who answers it, only an honest note that
 * their agency has asked for help. By plain rules: no AI.
 */
class SupportHandover
{
    /** Where a conversation stands. */
    public const BOT = 'bot';

    public const OWNER = 'owner';

    public const SUPPORT = 'support';

    public const ANSWERED = 'answered';

    private const FINISHED = ['resolved', 'closed', 'rejected'];

    public const CLIENT_NOTE = 'Your agency has asked for help with this. There is no answer yet. I will tell you here when there is.';

    public function __construct(private Desk $desk, private SupportTicketService $tickets, private SecretScanner $secrets) {}

    /**
     * What the support form starts with, for the owner to check and change.
     *
     * @return array{title: string, description: string, expected_result: string, urgent: bool}
     */
    public function draft(DeskThread $thread): array
    {
        $lines = collect($this->desk->messages($thread));
        // A line holding what looks like a password or key is left out of the draft altogether, title included.
        $clean = fn (string $from, int $keep) => $lines->where('from', $from)->pluck('text')->map(fn ($t): string => trim((string) $t))
            ->filter(fn (string $t): bool => $t !== '' && $this->secrets->scan($t) === [])->take(-$keep)->values();
        $client = $clean('client', 5);
        $bot = $clean('bot', 3);
        $safe = fn ($items) => $items->map(fn (string $t): string => '- '.mb_substr($t, 0, 500))->implode("\n");

        $last = (string) ($client->last() ?? 'A question from a client');
        $title = 'A client asked: '.mb_substr(preg_replace('/\s+/', ' ', $last) ?? $last, 0, 120);
        $description = "One of our clients wrote:\n".$safe($client)
            .($bot->isEmpty() ? '' : "\n\nThe assistant already replied:\n".$safe($bot))
            ."\n\nUrgent for the client: ".($thread->urgent ? 'yes' : 'no').'.';

        return [
            'title' => $title,
            'description' => $description,
            'expected_result' => 'A clear answer I can give to the client.',
            'urgent' => (bool) $thread->urgent,
        ];
    }

    /**
     * Sends the (checked) draft as a support ticket and tells the client where it stands.
     *
     * @param  array{title: string, description: string, expected_result: string, urgent?: bool}  $data
     */
    public function send(User $owner, DeskThread $thread, array $data): \App\Models\Ticket
    {
        if ($thread->support_ticket_id !== null && ! $this->finished($thread)) {
            throw ValidationException::withMessages(['title' => 'Support already has this conversation. Wait for its answer first.']);
        }
        $ticket = $this->tickets->create($owner, [
            'type' => 'technical_support',
            'title' => $data['title'],
            'description' => $data['description'],
            'expected_result' => $data['expected_result'],
            'details' => ['goal' => 'Answer a question from one of our clients.'],
            'impact' => ['live_broken' => (bool) ($data['urgent'] ?? false)],
        ]);
        $thread->forceFill(['support_ticket_id' => $ticket->id, 'support_asked_at' => now()])->save();
        $thread->messages()->create(['sender' => 'bot', 'kind' => 'escalated', 'body' => self::CLIENT_NOTE]);

        return $ticket;
    }

    /** bot, owner, support or answered. */
    public function state(DeskThread $thread): string
    {
        if ($thread->support_ticket_id !== null && $thread->supportTicket !== null) {
            return $this->finished($thread) ? self::ANSWERED : self::SUPPORT;
        }

        return $thread->needs_owner ? self::OWNER : self::BOT;
    }

    private function finished(DeskThread $thread): bool
    {
        return $thread->supportTicket === null || in_array($thread->supportTicket->status, self::FINISHED, true);
    }
}
