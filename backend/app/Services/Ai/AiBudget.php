<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the AI helper inside its limits. A call is written down, at its highest likely cost, before it is made, one
 * caller at a time, so two people asking together cannot both take the last place.
 */
class AiBudget
{
    public const DAY_FULL = 'The AI helper has reached its limit for today. Please fill in the ticket yourself.';

    public const SPENT = 'The AI helper is paused because its budget is used up. Please fill in the ticket yourself.';

    public function callsToday(): int
    {
        return AiUsage::query()->where('created_at', '>=', CarbonImmutable::now(config('app.timezone'))->startOfDay())->count();
    }

    public function spent(): float
    {
        return (float) AiUsage::query()->sum('cost_usd');
    }

    public function cost(int $inputTokens, int $outputTokens): float
    {
        $price = config('ai.price_per_million');

        return ($inputTokens * $price['input'] + $outputTokens * $price['output']) / 1_000_000;
    }

    /**
     * The new usage row, or the reason there can be no call.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function reserve(array $attributes, float $estimate): AiUsage|string
    {
        return Cache::lock('ai-budget', 10)->block(5, function () use ($attributes, $estimate): AiUsage|string {
            if ($this->callsToday() >= (int) config('ai.daily_call_limit')) {
                return self::DAY_FULL;
            }
            if ($this->spent() + $estimate > (float) config('ai.budget_usd')) {
                return self::SPENT;
            }

            return AiUsage::create([...$attributes, 'status' => 'pending', 'cost_usd' => $estimate]);
        });
    }
}
