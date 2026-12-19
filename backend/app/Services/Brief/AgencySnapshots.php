<?php

namespace App\Services\Brief;

use App\Models\AgencyDailySnapshot;
use App\Services\AgencyInsights;
use App\Services\OwnerDashboardExtras;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each agency's key numbers, kept once a day, so the brief and reports can say "compared with last week". Plain SQL, no
 * AI. Recording the same day again replaces that day's numbers (the last reading of the day wins).
 */
class AgencySnapshots
{
    public function __construct(private OwnerDashboardExtras $extras, private AgencyInsights $insights) {}

    /** @return array<string, int|float> */
    public function measure(int $agencyId, ?CarbonImmutable $today = null): array
    {
        $today ??= AgencyInsights::today();
        $kpis = $this->extras->kpis($agencyId);
        $usage = $this->insights->usage($agencyId);
        $tickets = DB::table('tickets as t')->join('work_items as w', 'w.id', '=', 't.work_item_id')->where('w.agency_id', $agencyId);

        return [
            'open_projects' => $kpis['open_projects'],
            'overdue_projects' => (int) DB::table('work_items')->where('agency_id', $agencyId)->whereIn('status', AgencyInsights::OPEN)
                ->whereNotNull('due_date')->whereDate('due_date', '<', $today->toDateString())->count(),
            'tickets_in_progress' => $kpis['tickets_in_progress'],
            'tickets_waiting_on_you' => $kpis['tickets_waiting_on_you'],
            // A running total: the difference between two days is what was finished in between.
            'tickets_done_total' => (int) (clone $tickets)->where('t.status', 'done')->count(),
            'tickets_open' => (int) (clone $tickets)->whereNotIn('t.status', ['done', 'cancelled'])->count(),
            'month_hours' => round((float) $usage['month_hours'], 2),
            'week_hours' => round((float) $usage['week_hours'], 2),
            'clients' => $kpis['clients'],
        ];
    }

    /** @param  array<string, int|float>|null  $metrics  already measured, to save measuring twice */
    public function record(int $agencyId, ?array $metrics = null, ?CarbonImmutable $today = null): void
    {
        if (! Schema::hasTable('agency_daily_snapshots')) {
            return;
        }
        $today ??= AgencyInsights::today();
        $metrics ??= $this->measure($agencyId, $today);
        // Matched on the date alone: some databases keep a time with it.
        $row = AgencyDailySnapshot::query()->where('agency_id', $agencyId)->whereDate('day', $today->toDateString())->first();
        $row === null
            ? AgencyDailySnapshot::query()->create(['agency_id' => $agencyId, 'day' => $today->toDateString(), 'metrics' => $metrics])
            : $row->update(['metrics' => $metrics]);
    }

    /**
     * The numbers kept on the day closest to `$daysAgo` days back (looking up to 3 days further back for a gap), or null.
     *
     * @return array{day: string, metrics: array<string, int|float>}|null
     */
    public function around(int $agencyId, int $daysAgo, ?CarbonImmutable $today = null): ?array
    {
        if (! Schema::hasTable('agency_daily_snapshots')) {
            return null;
        }
        $today ??= AgencyInsights::today();
        $target = $today->subDays($daysAgo);
        $row = AgencyDailySnapshot::query()->where('agency_id', $agencyId)
            ->whereDate('day', '<=', $target->toDateString())->whereDate('day', '>=', $target->subDays(3)->toDateString())
            ->orderByDesc('day')->first();

        return $row === null ? null : ['day' => $row->day->toDateString(), 'metrics' => $row->metrics];
    }
}
