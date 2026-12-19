<?php

namespace App\Services;

use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How an open project is doing, in one word the owner can act on. Rules only, no AI:
 *  - late: past its due date and still open;
 *  - at_risk: its booked work runs past the due date, or it is due within 7 days with open tickets and nothing booked;
 *  - on_track: every other open project (including those without a due date).
 * Delivered and cancelled projects have no health. The same rules filter the list (apply) and label each row (of).
 */
class ProjectHealth
{
    public const STATES = ['on_track', 'at_risk', 'late'];

    public const OPEN = ['scheduled', 'in_progress'];

    public const SOON_DAYS = 7;

    /** @param 'on_track'|'at_risk'|'late'|'attention' $health */
    public static function apply(Builder $query, string $health, ?CarbonImmutable $today = null): Builder
    {
        // Older links (the dashboard brief) still say "overdue" for what is now called late.
        $health = $health === 'overdue' ? 'late' : $health;
        $today = ($today ?? self::today())->toDateString();
        $table = $query->getModel()->getTable();
        $query->whereIn("{$table}.status", self::OPEN);

        return match ($health) {
            'late' => $query->whereNotNull("{$table}.due_date")->whereDate("{$table}.due_date", '<', $today),
            'at_risk' => $query->whereNotNull("{$table}.due_date")->whereDate("{$table}.due_date", '>=', $today)->where(fn (Builder $q) => self::atRisk($q, $table, $today)),
            'attention' => $query->whereNotNull("{$table}.due_date")->where(fn (Builder $q) => $q->whereDate("{$table}.due_date", '<', $today)->orWhere(fn (Builder $q) => self::atRisk($q, $table, $today))),
            default => $query->where(fn (Builder $q) => $q->whereNull("{$table}.due_date")->orWhere(fn (Builder $q) => $q
                ->whereDate("{$table}.due_date", '>=', $today)->whereNot(fn (Builder $q) => self::atRisk($q, $table, $today)))),
        };
    }

    /** Booked past the due date, or due soon with open tickets and no work booked from today on. */
    private static function atRisk(Builder $query, string $table, string $today): void
    {
        $soon = CarbonImmutable::parse($today)->addDays(self::SOON_DAYS)->toDateString();
        $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('work_item_allocations as wa')
            ->whereColumn('wa.work_item_id', "{$table}.id")->whereRaw("DATE(wa.work_date) > DATE({$table}.due_date)"))
            ->orWhere(fn (Builder $q) => $q->whereDate("{$table}.due_date", '<=', $soon)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('work_item_allocations as wb')
                    ->whereColumn('wb.work_item_id', "{$table}.id")->whereDate('wb.work_date', '>=', $today))
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('tickets as tk')
                    ->whereColumn('tk.work_item_id', "{$table}.id")->whereNotIn('tk.status', ['done', 'cancelled'])));
    }

    /**
     * One project's health with the reason behind it. Uses the loaded allocations and ticket progress when present.
     *
     * @return array{state: string|null, reason: string|null, days: int|null, booked_until: string|null}
     */
    public static function of(WorkItem $item, ?CarbonImmutable $today = null): array
    {
        $today ??= self::today();
        if (! in_array($item->status, self::OPEN, true)) {
            return ['state' => null, 'reason' => $item->status, 'days' => null, 'booked_until' => null];
        }
        $due = $item->due_date ? CarbonImmutable::parse($item->due_date->toDateString())->startOfDay() : null;
        $allocations = $item->relationLoaded('allocations') ? $item->allocations : $item->allocations()->get();
        $lastDay = $allocations->max(fn ($a) => CarbonImmutable::parse($a->work_date)->toDateString());
        $lastDay = $lastDay ? CarbonImmutable::parse($lastDay)->startOfDay() : null;
        $bookedAhead = $allocations->contains(fn ($a) => CarbonImmutable::parse($a->work_date)->startOfDay()->greaterThanOrEqualTo($today));
        $openTickets = (int) ($item->tickets_open ?? max(0, (int) ($item->tickets_total ?? 0) - (int) ($item->tickets_done ?? 0)));
        $booked = $lastDay?->toDateString();

        if ($due === null) {
            return ['state' => 'on_track', 'reason' => 'no_due_date', 'days' => null, 'booked_until' => $booked];
        }
        if ($due->lessThan($today)) {
            return ['state' => 'late', 'reason' => 'past_due', 'days' => (int) $due->diffInDays($today), 'booked_until' => $booked];
        }
        if ($lastDay !== null && $lastDay->greaterThan($due)) {
            return ['state' => 'at_risk', 'reason' => 'booked_past_due', 'days' => (int) $due->diffInDays($lastDay), 'booked_until' => $booked];
        }
        if ($due->lessThanOrEqualTo($today->addDays(self::SOON_DAYS)) && ! $bookedAhead && $openTickets > 0) {
            return ['state' => 'at_risk', 'reason' => 'not_booked', 'days' => (int) $today->diffInDays($due), 'booked_until' => $booked];
        }

        return ['state' => 'on_track', 'reason' => 'on_schedule', 'days' => (int) $today->diffInDays($due), 'booked_until' => $booked];
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
