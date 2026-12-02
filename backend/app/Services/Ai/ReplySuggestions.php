<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\DeskThread;
use App\Models\User;
use App\Services\AgencyBrandingPresenter;
use App\Services\AwayDesk\Desk;
use App\Services\Support\SecretScanner;
use Throwable;

/**
 * "Suggest a reply" on a client's away-desk conversation: a draft for the owner to read, change and send, never sent from
 * here. Only the owner of that agency can ask, one press is one use of the daily limit, and asking again about the same
 * conversation is answered from the saved draft at no cost. In order: the switches, the secret check, the saved draft,
 * the limits, one call, and a check of what came back.
 */
class ReplySuggestions
{
    public const FAILED = 'A reply could not be suggested this time. Please write it yourself.';

    public const SECRET = 'This conversation holds what looks like a password or key, so it was not sent. Please write the reply yourself.';

    private const PURPOSE = 'desk_reply';

    public function __construct(private ReplyWriter $writer, private AiBudget $budget, private Desk $desk, private SecretScanner $secrets) {}

    public function available(User $user): bool
    {
        return (bool) config('ai.reply.enabled') && AiAccess::allows($user) && $this->writer->ready();
    }

    /**
     * @return array{reply: string|null, message: string|null, reused: bool}
     */
    public function suggest(User $user, DeskThread $thread): array
    {
        abort_unless($this->available($user) && $thread->agency_id === $user->agency_id, 404);
        $request = $this->request($user, $thread);
        if ($request['messages'] === []) {
            return ['reply' => null, 'message' => self::FAILED, 'reused' => false];
        }
        if ($this->secrets->scan(...array_column($request['messages'], 'text')) !== []) {
            return ['reply' => null, 'message' => self::SECRET, 'reused' => false];
        }
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-reply' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));

        $saved = AiUsage::query()->where('agency_id', $user->agency_id)->where('input_hash', $hash)->where('purpose', self::PURPOSE)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return ['reply' => (string) ($saved->reply['reply'] ?? ''), 'message' => null, 'reused' => true];
        }

        $usage = $this->budget->reserve([
            'agency_id' => $user->agency_id, 'user_id' => $user->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash,
        ], $driver === 'fake' ? 0.0 : $this->estimate($request));
        if (is_string($usage)) {
            return ['reply' => null, 'message' => $usage, 'reused' => false];
        }

        try {
            $answer = $this->writer->write($request);
        } catch (Throwable $e) {
            report($e);
            // What it cost is unknown, so the estimate stays counted.
            $usage->update(['status' => 'failed']);

            return ['reply' => null, 'message' => self::FAILED, 'reused' => false];
        }
        $reply = $this->checked($answer->draft['reply'] ?? null);
        $usage->update([
            'status' => $reply === null ? 'failed' : 'ok', 'reply' => $reply === null ? null : ['reply' => $reply],
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens,
            'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return ['reply' => $reply, 'message' => $reply === null ? self::FAILED : null, 'reused' => false];
    }

    /** What this agency has used and has left today (see AiBudget::allowance). @return array{limit: int, used: int, left: int, paused: bool} */
    public function allowance(User $user): array
    {
        return $this->budget->allowance((int) $user->agency_id, 0.0, $user);
    }

    /**
     * Everything the writer is given: the agency's name and the latest lines of this conversation, cut short.
     *
     * @return array{team: string, messages: list<array{from: string, text: string}>}
     */
    public function request(User $user, DeskThread $thread): array
    {
        $lines = collect($this->desk->messages($thread))->map(fn (array $m): array => [
            'from' => $m['from'] === 'bot' ? 'assistant' : ($m['from'] === 'client' ? 'client' : 'owner'),
            'text' => mb_substr(trim((string) $m['text']), 0, (int) config('ai.reply.line_chars')),
        ])->filter(fn (array $m): bool => $m['text'] !== '')->take(-(int) config('ai.reply.lines'))->values()->all();

        return ['team' => $user->agency ? AgencyBrandingPresenter::displayName($user->agency) : 'the agency', 'messages' => $lines];
    }

    /** The most one call is likely to cost: the text and instructions sent, and a reply of full length. */
    private function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.reply.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.reply.max_output_tokens'));
    }

    /** A reply of plain text that fits what the desk accepts, or nothing. */
    private function checked(mixed $reply): ?string
    {
        if (! is_string($reply)) {
            return null;
        }
        $reply = trim($reply);
        if ($reply === '' || mb_strlen($reply) > (int) config('away_desk.max_length') || $this->secrets->scan($reply) !== []) {
            return null;
        }

        return $reply;
    }
}
