<?php

namespace App\Services;

use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How long this agency's own finished tickets really took, by work type: the middle value of the hours logged. It reads
 * one agency only, uses no AI and sends nothing anywhere. With fewer than "min_tickets" finished tickets of a type, that
 * type has no figure of its own and the general table in config/ticket_suggestions.php applies.
 */
class AgencyUsualHours
{
    /**
     * @return array<string, array{hours: float, tickets: int}> work type => the agency's usual hours (quarter hours) and how many tickets that rests on
     */
    public function forAgency(int $agencyId): array
    {
        if (! Schema::hasTable('ticket_details')) {
            return [];
        }
        $rows = Ticket::query()
            ->join('ticket_details as d', 'd.ticket_id', '=', 'tickets.id')
            ->join('time_entries as te', function ($join): void {
                $join->on('te.ticket_id', '=', 'tickets.id')->whereNull('te.deleted_at');
            })
            ->where('tickets.agency_id', $agencyId)->whereNull('tickets.type')->where('tickets.status', 'done')
            ->whereNotNull('d.work_type')
            ->groupBy('tickets.id', 'd.work_type')
            ->get(['tickets.id', 'd.work_type', DB::raw('SUM(te.minutes) AS minutes')]);

        $need = max(1, (int) config('ticket_suggestions.agency_hours.min_tickets', 5));
        $result = [];
        foreach ($rows->where('minutes', '>', 0)->groupBy('work_type') as $type => $group) {
            if ($group->count() < $need) {
                continue;
            }
            $hours = $group->map(fn ($row): float => (float) $row->minutes / 60)->sort()->values();
            $middle = $hours->count() % 2 === 1
                ? $hours[intdiv($hours->count(), 2)]
                : ($hours[$hours->count() / 2 - 1] + $hours[$hours->count() / 2]) / 2;
            $result[(string) $type] = ['hours' => max(0.25, round($middle * 4) / 4), 'tickets' => $group->count()];
        }

        return $result;
    }

    /**
     * The usual hours for one work type: the agency's own figure, else the general one, else nothing.
     *
     * @return array{hours: float, tickets: int|null, source: string}|null
     */
    public function forType(int $agencyId, ?string $type): ?array
    {
        if ($type === null) {
            return null;
        }
        $own = $this->forAgency($agencyId)[$type] ?? null;
        if ($own !== null) {
            return ['hours' => $own['hours'], 'tickets' => $own['tickets'], 'source' => 'agency'];
        }
        $general = config('ticket_suggestions.usual_hours', [])[$type] ?? null;

        return $general === null ? null : ['hours' => (float) $general, 'tickets' => null, 'source' => 'general'];
    }

    /**
     * The general table with this agency's own figures laid over it: what the ticket writer starts its estimate from.
     *
     * @return array<string, int|float>
     */
    public function merged(int $agencyId): array
    {
        $table = config('ticket_suggestions.usual_hours', []);
        foreach ($this->forAgency($agencyId) as $type => $own) {
            $table[$type] = $own['hours'];
        }

        return $table;
    }
}
