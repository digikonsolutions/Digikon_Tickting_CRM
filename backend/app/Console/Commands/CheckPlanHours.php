<?php

namespace App\Console\Commands;

use App\Models\AgencyContract;
use App\Services\PlanHours;
use Illuminate\Console\Command;

/** Ends plans whose monthly hours are used up, counting timers that are still running. */
class CheckPlanHours extends Command
{
    protected $signature = 'plans:check-hours';

    protected $description = 'End agency plans whose hours for the month are used up';

    public function handle(PlanHours $hours): int
    {
        $ended = AgencyContract::query()->whereNotNull('live_agency_id')->whereNotNull('hours_per_month')->pluck('agency_id')
            ->filter(fn (int|string $agencyId): bool => $hours->check((int) $agencyId, true))->count();
        $this->info("{$ended} plan(s) ended.");

        return self::SUCCESS;
    }
}
