<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Services\Brief\AgencySnapshots;
use Illuminate\Console\Command;
use Throwable;

/** Keeps today's key numbers of every active agency, for "compared with last week" in the brief and reports. */
class SnapshotAgencies extends Command
{
    protected $signature = 'agencies:snapshot';

    protected $description = "Record each active agency's key numbers for today";

    public function handle(AgencySnapshots $snapshots): int
    {
        $done = 0;
        Agency::query()->where('status', 'active')->select('id')->chunkById(100, function ($agencies) use ($snapshots, &$done): void {
            foreach ($agencies as $agency) {
                try {
                    $snapshots->record($agency->id);
                    $done++;
                } catch (Throwable $e) {
                    // One agency's problem must not stop the others.
                    report($e);
                }
            }
        });
        $this->info("Recorded {$done} ".($done === 1 ? 'agency' : 'agencies').'.');

        return self::SUCCESS;
    }
}
