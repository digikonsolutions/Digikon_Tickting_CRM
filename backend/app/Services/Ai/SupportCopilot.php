<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Services\Support\SecretScanner;
use App\Services\Support\StaffCapability;
use Throwable;

/**
 * The support copilot for our own staff: a short summary of a ticket's conversation, or a draft reply to read, change and
 * send. Staff only; a button press is one use of the shared daily limit, and the same conversation asked again is answered
 * from the saved text at no cost. Only the ticket's own text and its public messages are sent: internal notes never are.
 */
class SupportCopilot
{
    public const MODES = ['summary', 'reply'];

    public const FAILED = 'The copilot could not answer this time. Please read the ticket yourself.';

    public const SECRET = 'This conversation holds what looks like a password or key, so it was not sent.';

    private const PURPOSE = 'support_copilot';

    public function __construct(private ThreadAssistant $assistant, private AiBudget $budget, private SecretScanner $secrets) {}

    public function available(User $staff): bool
    {
        return (bool) config('ai.copilot.enabled') && (bool) config('ai.enabled') && StaffCapability::isStaff($staff) && $this->assistant->ready();
    }

    /** @return array{text: string|null, message: string|null, reused: bool} */
    public function run(User $staff, Ticket $ticket, string $mode): array
    {
        abort_unless($this->available($staff) && in_array($mode, self::MODES, true), 404);
        $request = $this->request($ticket, $mode);
        if ($request['messages'] === [] && $mode === 'reply') {
            return ['text' => null, 'message' => 'There is no message from the customer to answer yet.', 'reused' => false];
        }
        if ($this->secrets->scan((string) $request['ticket']['title'], (string) $request['ticket']['description'], ...array_column($request['messages'], 'text')) !== []) {
            return ['text' => null, 'message' => self::SECRET, 'reused' => false];
        }
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-copilot' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));

        $saved = AiUsage::query()->where('input_hash', $hash)->where('purpose', self::PURPOSE)->where('status', 'ok')->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return ['text' => (string) ($saved->reply['text'] ?? ''), 'message' => null, 'reused' => true];
        }
        // Staff work for everyone, so a use counts against the installation's limit, not against one agency's.
        $usage = $this->budget->reserve(['agency_id' => null, 'user_id' => $staff->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash], $driver === 'fake' ? 0.0 : $this->estimate($request));
        if (is_string($usage)) {
            return ['text' => null, 'message' => $usage, 'reused' => false];
        }

        try {
            $answer = $this->assistant->assist($request);
        } catch (Throwable $e) {
            report($e);
            $usage->update(['status' => 'failed']);

            return ['text' => null, 'message' => self::FAILED, 'reused' => false];
        }
        $text = $this->checked($answer->draft['text'] ?? null);
        $usage->update([
            'status' => $text === null ? 'failed' : 'ok', 'reply' => $text === null ? null : ['text' => $text],
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return ['text' => $text, 'message' => $text === null ? self::FAILED : null, 'reused' => false];
    }

    /**
     * Everything the assistant is given: the ticket's own text and its latest public messages, cut short. Internal notes are
     * never read.
     *
     * @return array{mode: string, ticket: array<string, string|null>, messages: list<array{from: string, text: string}>}
     */
    public function request(Ticket $ticket, string $mode): array
    {
        $comments = TicketComment::query()->with('user:id,role')->where('ticket_id', $ticket->id)->where('is_internal', false)->orderByDesc('id')->limit((int) config('ai.copilot.messages'))->get()->reverse()->values();
        $messages = $comments->map(fn (TicketComment $c): array => [
            'from' => in_array($c->user?->role?->value, ['agency_owner', 'agency_client', 'agency_member'], true) ? 'agency' : 'support',
            'text' => mb_substr(trim((string) $c->body), 0, (int) config('ai.copilot.text_chars')),
        ])->filter(fn (array $m): bool => $m['text'] !== '')->values()->all();

        return [
            'mode' => $mode,
            'ticket' => [
                'title' => $ticket->title, 'type' => $ticket->type, 'priority' => $ticket->priority, 'status' => $ticket->status,
                'description' => mb_substr(trim((string) $ticket->description), 0, (int) config('ai.copilot.text_chars') * 2),
            ],
            'messages' => $messages,
        ];
    }

    private function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.copilot.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.copilot.max_output_tokens'));
    }

    private function checked(mixed $text): ?string
    {
        $text = is_string($text) ? trim($text) : '';

        return $text === '' || mb_strlen($text) > 2000 || $this->secrets->scan($text) !== [] ? null : $text;
    }
}
