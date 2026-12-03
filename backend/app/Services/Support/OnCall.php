<?php

namespace App\Services\Support;

use App\Models\OnCallShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Who on our team is on call. With a rota, the person whose shift started first is told first and the others are the
 * backup. With no rota (or nobody on shift right now) the managers are told, exactly as before, so nothing is ever left
 * unannounced because a rota was forgotten.
 */
class OnCall
{
    /** @return Collection<int, User> the people on shift at this moment, first to be told first */
    public function now(?CarbonImmutable $at = null): Collection
    {
        if (! Schema::hasTable('on_call_shifts')) {
            return collect();
        }
        $at ??= CarbonImmutable::now();

        return OnCallShift::query()->with('user')->where('starts_at', '<=', $at)->where('ends_at', '>', $at)
            ->orderBy('starts_at')->orderBy('id')->get()
            ->map(fn (OnCallShift $s): ?User => $s->user)
            ->filter(fn (?User $u): bool => $u !== null && $u->is_active)->unique('id')->values();
    }

    /** Who is told first about a critical ticket: the first person on call, else the managers. @return Collection<int, User> */
    public function first(): Collection
    {
        $now = $this->now();

        return $now->isNotEmpty() ? collect([$now->first()]) : app(SupportNotificationPlanner::class)->managers();
    }

    /** Who is told when the first person has not answered: the backup on call, else the managers. @return Collection<int, User> */
    public function backup(): Collection
    {
        $now = $this->now();

        return $now->count() > 1 ? $now->slice(1)->values() : app(SupportNotificationPlanner::class)->managers();
    }

    /** Everyone who can be asked to be on call: administrators and the employees who manage support. @return Collection<int, User> */
    public function candidates(): Collection
    {
        return app(SupportNotificationPlanner::class)->managers()->sortBy('name')->values();
    }
}
