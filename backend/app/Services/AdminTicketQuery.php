<?php

namespace App\Services;

use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The admin ticket directory's filters in one place, so the list, the summary cards and the report export
 * always agree on which tickets are "in view". Project tickets only: support-module tickets have no project.
 */
class AdminTicketQuery
{
    public const OPEN_EXCLUDED = ['done', 'cancelled'];

    public const PRIORITIES = ['urgent', 'high', 'normal', 'low'];

    public static function today(): string
    {
        return CarbonImmutable::now(config('app.timezone'))->toDateString();
    }

    /**
     * @param array<string, mixed> $filters  status, priority, agency_id, employee_id, waiting_on, search, overdue
     * @param list<string> $skip  filter names to ignore (the summary ignores status and priority so its cards show every bucket)
     */
    public static function filtered(array $filters, array $skip = []): Builder
    {
        $use = fn (string $name) => in_array($name, $skip, true) ? null : ($filters[$name] ?? null);

        return Ticket::query()
            ->whereNotNull('tickets.work_item_id')
            ->when($use('status'), fn ($query, $status) => $query->where('tickets.status', $status))
            ->when($use('priority'), fn ($query, $priority) => $query->where('tickets.priority', $priority))
            ->when($use('agency_id'), fn ($query, $agencyId) => $query->where('tickets.agency_id', $agencyId))
            // The person doing the work: whoever the ticket is lent to, otherwise the project's employee.
            ->when($use('employee_id'), fn ($query, $employeeId) => $query->workedBy((int) $employeeId))
            ->when($use('manager_id'), fn ($query, $managerId) => $query->whereHas('agency.profile', fn ($p) => $p->where('account_manager_id', $managerId)))
            ->when($use('overdue'), fn ($query) => self::overdue($query))
            ->when($use('due_soon'), fn ($query) => self::dueSoon($query))
            ->when($use('period'), fn ($query, $period) => $query->where('tickets.created_at', '>=', self::periodStart($period)))
            ->when($use('created_from'), fn ($query, $from) => $query->where('tickets.created_at', '>=', CarbonImmutable::parse($from, config('app.timezone'))->startOfDay()))
            ->when($use('created_to'), fn ($query, $to) => $query->where('tickets.created_at', '<=', CarbonImmutable::parse($to, config('app.timezone'))->endOfDay()))
            ->when($use('waiting_on'), function ($query, $waitingOn): void {
                $statuses = match ($waitingOn) {
                    'client' => ['in_review', 'waiting_on_client'],
                    'employee' => ['todo', 'in_progress', 'changes_requested'],
                    'team' => ['blocked', 'in_internal_review'],
                    default => [],
                };
                $query->whereIn('tickets.status', $statuses);
            })
            ->when($use('search'), function ($query, $search): void {
                $query->where(function ($q) use ($search): void {
                    $q->where('tickets.title', 'like', "%{$search}%")
                        // The person doing the work: a helper it was lent to, otherwise the project's employee.
                        ->orWhereHas('helper', fn ($u) => $u->where('name', 'like', "%{$search}%"))
                        ->orWhere(fn ($own) => $own->whereNull('tickets.helper_id')
                            ->whereHas('workItem.employee', fn ($u) => $u->where('name', 'like', "%{$search}%")));
                    $lastHyphenPos = strrpos($search, '-');
                    if ($lastHyphenPos !== false) {
                        $prefix = substr($search, 0, $lastHyphenPos);
                        $num = substr($search, $lastHyphenPos + 1);
                        if (ctype_digit($num)) {
                            $q->orWhere(function ($sub) use ($prefix, $num): void {
                                $sub->where('tickets.number', (int) $num)
                                    ->whereHas('agency', fn ($agencyQ) => $agencyQ->where('ticket_prefix', $prefix));
                            });
                        }
                    }
                });
            });
    }

    /** Start of today, of this week (Monday) or of this month, in the app timezone. */
    public static function periodStart(string $period): CarbonImmutable
    {
        $now = CarbonImmutable::now(config('app.timezone'));

        return match ($period) {
            'week' => $now->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $now->startOfMonth(),
            default => $now->startOfDay(),
        };
    }

    /** When a done ticket was finished: its resolved time if set, else the status change to done. */
    public static function completedAt(Ticket $ticket): ?CarbonImmutable
    {
        if ($ticket->status !== 'done') {
            return null;
        }
        $at = $ticket->resolved_at ?? $ticket->closed_at ?? $ticket->latestStatusEvent?->created_at ?? $ticket->updated_at;

        return $at ? CarbonImmutable::instance($at) : null;
    }

    /** Work order for the list: not started first, then moving, waiting, blocked; finished and cancelled last. */
    public static function orderByStatus(Builder $query): Builder
    {
        return $query->orderByRaw("CASE tickets.status WHEN 'todo' THEN 0 WHEN 'in_progress' THEN 1 WHEN 'changes_requested' THEN 2 WHEN 'in_internal_review' THEN 3 WHEN 'in_review' THEN 4 WHEN 'waiting_on_client' THEN 5 WHEN 'blocked' THEN 6 WHEN 'done' THEN 7 ELSE 8 END");
    }

    public static function open(Builder $query): Builder
    {
        return $query->whereNotIn('tickets.status', self::OPEN_EXCLUDED);
    }

    /** Still open and due today or in the next seven days. */
    public static function dueSoon(Builder $query): Builder
    {
        $today = self::today();

        return self::open($query)->whereNotNull('tickets.due_date')
            ->whereDate('tickets.due_date', '>=', $today)
            ->whereDate('tickets.due_date', '<=', CarbonImmutable::parse($today)->addDays(7)->toDateString());
    }

    public static function overdue(Builder $query): Builder
    {
        return self::open($query)->whereNotNull('tickets.due_date')->whereDate('tickets.due_date', '<', self::today());
    }
}
