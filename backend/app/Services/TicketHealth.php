<?php

namespace App\Services;

use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How an open ticket is doing, in one word the owner can act on. Rules only, no AI:
 *  - late: past its due date and still open;
 *  - stuck: being worked on (in progress, in internal review, changes requested or blocked) with no change, comment or
 *    time logged for STUCK_DAYS days;
 *  - at_risk: due within SOON_DAYS days and not started, or most of its estimated hours (RISK_SHARE) already logged while
 *    it is not yet with someone for review;
 *  - on_track: every other open ticket, including those waiting on the owner (shown by their age, not as a problem).
 * Done and cancelled tickets have no health. The same rules filter the list (apply) and label each row (of); the
 * order of the checks above is the order of precedence, so a ticket is in exactly one state.
 */
class TicketHealth
{
    public const STATES = ['on_track', 'at_risk', 'late', 'stuck'];

    public const CLOSED = ['done', 'cancelled'];

    /** Statuses where someone is working on it, so silence means it is stuck. */
    public const WORKING = ['in_progress', 'in_internal_review', 'changes_requested', 'blocked'];

    /** Statuses where the ball is with the agency owner (or the reviewer), not with the employee. */
    public const WAITING = ['in_review', 'waiting_on_client'];

    public const STUCK_DAYS = 5;

    public const SOON_DAYS = 2;

    public const RISK_SHARE = 0.8;

    /** The owner's own service target: a ticket waiting on them for this many days or more is past its review time. */
    public const REVIEW_TARGET_DAYS = 2;

    /** @param 'on_track'|'at_risk'|'late'|'stuck'|'attention' $health */
    public static function apply(Builder $query, string $health, ?CarbonImmutable $today = null): Builder
    {
        $today = ($today ?? self::today())->toDateString();
        $table = $query->getModel()->getTable();
        $query->whereNotIn("{$table}.status", self::CLOSED);

        return match ($health) {
            'late' => $query->where(fn (Builder $q) => self::late($q, $table, $today)),
            'stuck' => $query->where(fn (Builder $q) => self::stuck($q, $table, $today)),
            'at_risk' => $query->where(fn (Builder $q) => self::atRisk($q, $table, $today)),
            'attention' => $query->where(fn (Builder $q) => $q->where(fn (Builder $q) => self::late($q, $table, $today))
                ->orWhere(fn (Builder $q) => self::stuck($q, $table, $today))
                ->orWhere(fn (Builder $q) => self::atRisk($q, $table, $today))),
            default => $query->whereNot(fn (Builder $q) => $q->where(fn (Builder $q) => self::late($q, $table, $today))
                ->orWhere(fn (Builder $q) => self::stuck($q, $table, $today))
                ->orWhere(fn (Builder $q) => self::atRisk($q, $table, $today))),
        };
    }

    /** Tickets waiting on the owner for REVIEW_TARGET_DAYS or more since their last change. */
    public static function reviewOverdue(Builder $query, ?CarbonImmutable $today = null): Builder
    {
        $since = ($today ?? self::today())->subDays(self::REVIEW_TARGET_DAYS - 1);
        $table = $query->getModel()->getTable();

        return $query->whereIn("{$table}.status", self::WAITING)->where("{$table}.updated_at", '<', $since);
    }

    private static function late(Builder $q, string $table, string $today): void
    {
        $q->whereNotNull("{$table}.due_date")->whereDate("{$table}.due_date", '<', $today);
    }

    /** Not late, being worked on, and quiet for STUCK_DAYS days. */
    private static function stuck(Builder $q, string $table, string $today): void
    {
        $since = CarbonImmutable::parse($today)->subDays(self::STUCK_DAYS - 1);
        $q->whereIn("{$table}.status", self::WORKING)
            ->whereNot(fn (Builder $q) => self::late($q, $table, $today))
            ->where("{$table}.updated_at", '<', $since)
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('time_entries as te')->whereColumn('te.ticket_id', "{$table}.id")->where('te.created_at', '>=', $since))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('ticket_comments as tc')->whereColumn('tc.ticket_id', "{$table}.id")->where('tc.created_at', '>=', $since));
    }

    /** Not late, not stuck, and either due very soon without a start or close to its estimate. */
    private static function atRisk(Builder $q, string $table, string $today): void
    {
        $soon = CarbonImmutable::parse($today)->addDays(self::SOON_DAYS)->toDateString();
        $q->whereNot(fn (Builder $q) => self::late($q, $table, $today))
            ->whereNot(fn (Builder $q) => self::stuck($q, $table, $today))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where("{$table}.status", 'todo')->whereNotNull("{$table}.due_date")->whereDate("{$table}.due_date", '<=', $soon))
                ->orWhere(fn (Builder $q) => $q->whereNotIn("{$table}.status", self::WAITING)->where("{$table}.estimated_hours", '>', 0)
                    ->whereRaw('(SELECT COALESCE(SUM(tm.minutes), 0) FROM time_entries tm WHERE tm.ticket_id = '.$table.'.id) >= '.$table.'.estimated_hours * '.(60 * self::RISK_SHARE)))
            );
    }

    /**
     * One ticket's health with the reason. Uses `logged_minutes`, `last_comment_at` and `last_time_at` when the list query
     * loaded them (withSum / withMax), and asks the database otherwise.
     *
     * @return array{state: string|null, reason: string|null, days: int|null, percent: int|null}
     */
    public static function of(Ticket $ticket, ?CarbonImmutable $today = null): array
    {
        $today ??= self::today();
        if (in_array($ticket->status, self::CLOSED, true)) {
            return ['state' => null, 'reason' => $ticket->status, 'days' => null, 'percent' => null];
        }
        $due = $ticket->due_date ? CarbonImmutable::parse($ticket->due_date->toDateString())->startOfDay() : null;
        if ($due !== null && $due->lessThan($today)) {
            return ['state' => 'late', 'reason' => 'past_due', 'days' => (int) $due->diffInDays($today), 'percent' => null];
        }

        $touched = collect([
            $ticket->updated_at,
            self::loaded($ticket, 'last_comment_at') ? $ticket->getAttribute('last_comment_at') : $ticket->comments()->max('created_at'),
            self::loaded($ticket, 'last_time_at') ? $ticket->getAttribute('last_time_at') : $ticket->timeEntries()->max('created_at'),
        ])->filter()->map(fn ($at) => CarbonImmutable::parse($at))->max();
        $idle = $touched ? (int) $touched->startOfDay()->diffInDays($today) : 0;
        if (in_array($ticket->status, self::WORKING, true) && $idle >= self::STUCK_DAYS) {
            return ['state' => 'stuck', 'reason' => 'stuck', 'days' => $idle, 'percent' => null];
        }

        if ($ticket->status === 'todo' && $due !== null && $due->lessThanOrEqualTo($today->addDays(self::SOON_DAYS))) {
            return ['state' => 'at_risk', 'reason' => 'due_soon_not_started', 'days' => (int) $today->diffInDays($due), 'percent' => null];
        }
        $estimate = (float) $ticket->estimated_hours;
        $logged = (int) (self::loaded($ticket, 'logged_minutes') ? $ticket->getAttribute('logged_minutes') : $ticket->timeEntries()->sum('minutes'));
        if ($estimate > 0 && ! in_array($ticket->status, self::WAITING, true) && $logged >= $estimate * 60 * self::RISK_SHARE) {
            return ['state' => 'at_risk', 'reason' => 'hours_nearly_used', 'days' => null, 'percent' => (int) round($logged / ($estimate * 60) * 100)];
        }
        if (in_array($ticket->status, self::WAITING, true)) {
            return ['state' => 'on_track', 'reason' => 'waiting_on_you', 'days' => $touched ? (int) $touched->startOfDay()->diffInDays($today) : 0, 'percent' => null];
        }

        return ['state' => 'on_track', 'reason' => $due === null ? 'no_due_date' : 'on_schedule', 'days' => $due ? (int) $today->diffInDays($due) : null, 'percent' => null];
    }

    /** True when the list query already fetched this aggregate (even if it came back empty), so no extra query is needed. */
    private static function loaded(Ticket $ticket, string $attribute): bool
    {
        return array_key_exists($attribute, $ticket->getAttributes());
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
