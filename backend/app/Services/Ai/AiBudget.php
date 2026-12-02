<?php

namespace App\Services\Ai;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the AI helper inside its limits. A call is written down, at its highest likely cost, before it is made, one
 * caller at a time, so two people asking together cannot both take the last place.
 *
 * Inside one agency the allowance is shared fairly: a client has a daily limit of their own, and the last few uses of
 * the agency's day are kept for the owner, so one client cannot leave the owner without the helper.
 */
class AiBudget
{
    public const DAY_FULL = 'The AI helper has reached its limit for today. Please fill in the ticket yourself.';

    public const PERSON_FULL = 'You have used your share of the AI helper for today. Please fill in the ticket yourself.';

    public const SPENT = 'The AI helper is paused because its budget is used up. Please fill in the ticket yourself.';

    /** Calls made since midnight: by everyone, by one agency, or by one person. */
    public function callsToday(?int $agencyId = null, ?int $userId = null): int
    {
        return AiUsage::query()->where('created_at', '>=', CarbonImmutable::now(config('app.timezone'))->startOfDay())
            ->when($agencyId !== null, fn ($query) => $query->where('agency_id', $agencyId))
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))->count();
    }

    /**
     * What one agency has used today and may still use. "left" also honours the limit for the whole installation, and
     * is nothing once the budget cannot pay for another call. For a client it also honours their own limit and the
     * uses kept back for the owner. No money figure is given.
     *
     * @return array{limit: int, used: int, left: int, paused: bool}
     */
    public function allowance(int $agencyId, float $nextCost = 0.0, ?User $user = null): array
    {
        $limit = $this->agencyLimit($agencyId);
        $used = $this->callsToday($agencyId);
        $paused = $this->spent() + $nextCost > (float) config('ai.budget_usd');
        $left = $paused ? 0 : max(0, min($limit - $used, (int) config('ai.daily_call_limit') - $this->callsToday()));
        if (! $paused && $user !== null && $user->role === Role::AgencyClient) {
            $left = max(0, min($left - $this->ownerReserve($agencyId), (int) config('ai.client_daily_limit') - $this->callsToday($agencyId, $user->id)));
        }

        return ['limit' => $limit, 'used' => $used, 'left' => $left, 'paused' => $paused];
    }

    /** What one administrator or employee may use a day, and how much of it is left (also honours the installation's limits). @return array{limit: int, used: int, left: int, paused: bool} */
    public function staffAllowance(User $user, float $nextCost = 0.0): array
    {
        $limit = $this->staffLimit($user->role);
        $used = $this->callsToday(null, $user->id);
        $paused = $this->spent() + $nextCost > (float) config('ai.budget_usd');
        $left = $paused ? 0 : max(0, min($limit - $used, (int) config('ai.daily_call_limit') - $this->callsToday()));

        return ['limit' => $limit, 'used' => $used, 'left' => $left, 'paused' => $paused];
    }

    public function staffLimit(Role $role): int
    {
        return (int) config($role === Role::Admin ? 'ai.staff.admin_daily_limit' : 'ai.staff.employee_daily_limit');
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
            $person = $attributes['user_id'] ?? null;
            if ($this->callsToday() >= (int) config('ai.daily_call_limit')
                || ($agency !== null && $this->callsToday((int) $agency) >= $this->agencyLimit((int) $agency))) {
                return self::DAY_FULL;
            }
            if ($agency !== null && $person !== null && $this->isClient((int) $person)) {
                // A client has a limit of their own, and cannot take the uses kept for the owner.
                if ($this->callsToday((int) $agency, (int) $person) >= (int) config('ai.client_daily_limit')) {
                    return self::PERSON_FULL;
                }
                if ($this->callsToday((int) $agency) >= $this->agencyLimit((int) $agency) - $this->ownerReserve((int) $agency)) {
                    return self::DAY_FULL;
                }
            }
            // Our own staff have no agency: each person has a daily limit of their own.
            if ($agency === null && $person !== null) {
                $role = User::query()->find($person, ['id', 'role'])?->role;
                if ($role !== null && $this->callsToday(null, (int) $person) >= $this->staffLimit($role)) {
                    return self::PERSON_FULL;
                }
            }
            if ($this->spent() + $estimate > (float) config('ai.budget_usd')) {
                return self::SPENT;
            }

            return AiUsage::create([...$attributes, 'status' => 'pending', 'cost_usd' => $estimate]);
        });
    }

    /** The daily limit of one agency: the one its plan sets (an administrator may set it), else the general limit. */
    public function agencyLimit(int $agencyId): int
    {
        $own = Agency::query()->whereKey($agencyId)->value('ai_daily_limit');

        return $own === null ? (int) config('ai.agency_daily_limit') : (int) $own;
    }

    /** Uses of the agency's day that only its owner can take, never more than half of the day. */
    private function ownerReserve(int $agencyId): int
    {
        return min((int) config('ai.owner_reserve'), intdiv($this->agencyLimit($agencyId), 2));
    }

    private function isClient(int $userId): bool
    {
        return User::query()->find($userId, ['id', 'role'])?->role === Role::AgencyClient;
    }
}
