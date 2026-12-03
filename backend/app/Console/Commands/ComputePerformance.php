<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Services\Performance\Reviews;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Computes and keeps last month's scorecards (so a trend exists to compare with). Plain rules: no AI, nothing is sent, no one
 * is told, and nothing is published. Only runs when the performance reviews are switched on.
 */
class ComputePerformance extends Command
{
    protected $signature = 'performance:compute {period? : YYYY-MM, default last month}';

    protected $description = 'Compute and keep the monthly employee scorecards';

    public function handle(Reviews $reviews): int
    {
        if (! $reviews->enabled()) {
            $this->line('Performance reviews are switched off.');

            return self::SUCCESS;
        }
        $period = (string) ($this->argument('period') ?: CarbonImmutable::now(config('app.timezone'))->subMonthNoOverflow()->format('Y-m'));
        $count = 0;
        foreach (User::query()->where('role', Role::Employee->value)->where('is_active', true)->orderBy('id')->get() as $employee) {
            $reviews->card($employee, $period);
            $count++;
        }
        $this->info("Computed {$count} scorecards for {$period}.");

        return self::SUCCESS;
    }
}
