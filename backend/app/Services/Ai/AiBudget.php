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

    /** Calls made since midnight: by everyone, or by one agency. */
    public function callsToday(?int $agencyId = null): int
    {
        return AiUsage::query()->where('created_at', '>=', CarbonImmutable::now(config('app.timezone'))->startOfDay())
            ->when($agencyId !== null, fn ($query) => $query->where('agency_id', $agencyId))->count();
    }

    /**
     * What one agency has used today and may still use. "left" also honours the limit for the whole installation, and
     * is nothing once the budget cannot pay for another call. No money figure is given.
     *
     * @return array{limit: int, used: int, left: int, paused: bool}
     */
    public function allowance(int $agencyId, float $nextCost = 0.0): array
    {
        $limit = (int) config('ai.agency_daily_limit');
        $used = $this->callsToday($agencyId);
        $paused = $this->spent() + $nextCost > (float) config('ai.budget_usd');
        $left = $paused ? 0 : max(0, min($limit - $used, (int) config('ai.daily_call_limit') - $this->callsToday()));

        return ['limit' => $limit, 'used' => $used, 'left' => $left, 'paused' => $paused];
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
            $agency = $attributes['agency_id'] ?? null;
            if ($this->callsToday() >= (int) config('ai.daily_call_limit')
                || ($agency !== null && $this->callsToday((int) $agency) >= (int) config('ai.agency_daily_limit'))) {
                return self::DAY_FULL;
            }
            if ($this->spent() + $estimate > (float) config('ai.budget_usd')) {
                return self::SPENT;
            }

            return AiUsage::create([...$attributes, 'status' => 'pending', 'cost_usd' => $estimate]);
        });
    }
}
