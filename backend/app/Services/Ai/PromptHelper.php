<?php

namespace App\Services\Ai;

use App\Models\User;
use Throwable;

/**
 * What the two prompt assistants share: the switches, the limits and the one call. They only prepare something to look
 * at; whatever the person then confirms is done by the ordinary screens' own endpoints. One press is one use of the
 * person's daily staff limit, and what comes back is never stored (it can hold a person's details).
 */
class PromptHelper
{
    public function __construct(private PromptWriter $writer, private AiBudget $budget) {}

    /** Our own staff, with the assistant switched on (on top of the AI and staff switches). */
    public function available(User $user): bool
    {
        return (bool) config('ai.bot.enabled') && AiAccess::staff($user) && $this->writer->ready();
    }

    public function testMode(): bool
    {
        return config('ai.driver') === 'fake';
    }

    /** @return array{limit: int, used: int, left: int, paused: bool} */
    public function allowance(User $user): array
    {
        return $this->budget->staffAllowance($user, $this->testMode() ? 0.0 : $this->estimate('', [], []));
    }

    /**
     * @param  array<string, mixed>  $request  everything that is sent besides the instructions
     * @param  array<string, mixed>  $schema
     * @return array{reply: array<string, mixed>|null, message: string|null} "message" says why there is no reply
     */
    public function ask(User $user, string $purpose, string $instructions, array $request, array $schema): array
    {
        $driver = (string) config('ai.driver');
        $usage = $this->budget->reserve([
            'agency_id' => null, 'user_id' => $user->id, 'purpose' => $purpose, 'driver' => $driver,
            'model' => $driver === 'fake' ? 'test-assistant' : (string) config('ai.model'),
            'input_hash' => hash('sha256', (string) json_encode($request)),
        ], $driver === 'fake' ? 0.0 : $this->estimate($instructions, $request, $schema));
        if (is_string($usage)) {
            return ['reply' => null, 'message' => match ($usage) {
                AiBudget::SPENT => 'The assistant is paused because the AI budget is used up. Please do this by hand.',
                AiBudget::PERSON_FULL => 'You have used your share of AI help for today. Please do this by hand.',
                default => 'AI help has reached its limit for today. Please do this by hand.',
            }];
        }

        try {
            $answer = $this->writer->write($instructions, $request, $schema);
        } catch (Throwable $e) {
            report($e);
            // What it cost is unknown, so the estimate stays counted.
            $usage->update(['status' => 'failed']);

            return ['reply' => null, 'message' => 'The assistant could not be reached. Please try again or do this by hand.'];
        }
        $usage->update([
            'status' => $answer->draft === [] ? 'failed' : 'ok',
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens,
            'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return $answer->draft === []
            ? ['reply' => null, 'message' => 'The assistant could not work that out. Please say it another way.']
            : ['reply' => $answer->draft, 'message' => null];
    }

    /** The days ahead by name, so "Friday" or "next week" can be turned into a date. @return array<string, mixed> */
    public static function calendar(): array
    {
        $today = now(config('app.timezone'))->startOfDay();
        $ahead = [];
        for ($i = 1; $i <= 14; $i++) {
            $day = $today->copy()->addDays($i);
            $ahead[$day->toDateString()] = $day->format('l');
        }

        return ['today' => $today->toDateString(), 'weekday' => $today->format('l'), 'coming_days' => $ahead];
    }

    private function estimate(string $instructions, array $request, array $schema): float
    {
        $sent = strlen($instructions) + strlen((string) json_encode($request)) + strlen((string) json_encode($schema));
        $inputTokens = (int) ceil($sent / 3) + (int) config('ai.bot.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.bot.max_output_tokens'));
    }
}
