<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\User;
use App\Services\Support\SecretScanner;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Ask Claude to understand this": turns a typed question the rules could not place into one of the asker's preset
 * questions. In the same order as TicketDrafts: the switch, the secret check, a saved reply for the same question, the
 * shared limits, one call, and a check of what came back. Claude writes no answer; the database does.
 */
class QuestionHelp
{
    public const FAILED = 'Claude could not be reached. Pick a question below.';

    public const UNCLEAR = 'Claude did not find a question that answers this. Pick one below, or ask in other words.';

    public const SECRET = 'This looks like it contains a password or key, so it was not sent. Please remove it.';

    private const PURPOSE = 'chat_question';

    public function __construct(private QuestionMatcher $matcher, private AiBudget $budget, private SecretScanner $secrets) {}

    public function available(User $user): bool
    {
        return AiAccess::allows($user) && $this->matcher->ready();
    }

    public function testMode(): bool
    {
        return config('ai.driver') === 'fake';
    }

    /** What this agency has used and has left today; the ticket helper draws on the same count. @return array{limit: int, used: int, left: int, paused: bool} */
    public function allowance(User $user): array
    {
        $next = $this->testMode() ? 0.0 : $this->estimate(['question' => '', 'choices' => []]);

        if ($user->agency_id === null) {
            return $this->budget->staffAllowance($user, $next);
        }

        return $this->budget->allowance((int) $user->agency_id, $next, $user);
    }

    /**
     * @param  array<string, string>  $choices  the questions this person may ask, key => label
     * @return array{key: string|null, message: string|null, reused: bool}
     */
    public function pick(User $user, string $question, array $choices): array
    {
        abort_unless($this->available($user), 404);
        $question = trim($question);
        if ($this->secrets->scan($question) !== []) {
            throw ValidationException::withMessages(['message' => self::SECRET]);
        }
        $request = ['question' => $question, 'choices' => $choices];
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-matcher' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([self::PURPOSE, $driver, $model, $request]));

        $saved = AiUsage::query()->where('agency_id', $user->agency_id)->where('input_hash', $hash)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return $this->picked($saved->reply['question'] ?? null, $choices, true);
        }

        $estimate = $driver === 'fake' ? 0.0 : $this->estimate($request);
        $usage = $this->budget->reserve([
            'agency_id' => $user->agency_id, 'user_id' => $user->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash,
        ], $estimate);
        if (is_string($usage)) {
            // The shared limit messages speak of tickets; here the buttons are the way on.
            return ['key' => null, 'message' => $usage === AiBudget::SPENT ? 'AI help is paused because its budget is used up. Pick a question below.' : 'AI help has reached its limit for today. Pick a question below.', 'reused' => false];
        }

        try {
            $reply = $this->matcher->match($request);
        } catch (Throwable $e) {
            report($e);
            // What it cost is unknown, so the estimate stays counted.
            $usage->update(['status' => 'failed']);

            return ['key' => null, 'message' => self::FAILED, 'reused' => false];
        }
        $key = $reply->draft['question'] ?? null;
        $key = is_string($key) && isset($choices[$key]) ? $key : null;
        $usage->update([
            // An empty reply (refused or cut off) is not saved for reuse; "none of these" is a real reply.
            'status' => array_key_exists('question', $reply->draft) ? 'ok' : 'failed', 'reply' => ['question' => $key],
            'input_tokens' => $reply->inputTokens, 'output_tokens' => $reply->outputTokens,
            'cost_usd' => $this->budget->cost($reply->inputTokens, $reply->outputTokens),
        ]);

        return $this->picked($key, $choices, false);
    }

    /** The most one call is likely to cost: the text and instructions sent, and a reply of full length. */
    public function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen(json_encode($request)) / 3) + (int) config('chatbot.ai.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('chatbot.ai.max_output_tokens'));
    }

    /**
     * @param  array<string, string>  $choices
     * @return array{key: string|null, message: string|null, reused: bool}
     */
    private function picked(?string $key, array $choices, bool $reused): array
    {
        $known = $key !== null && isset($choices[$key]);

        return ['key' => $known ? $key : null, 'message' => $known ? null : self::UNCLEAR, 'reused' => $reused];
    }
}
