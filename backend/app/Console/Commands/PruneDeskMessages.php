<?php

namespace App\Console\Commands;

use App\Models\DeskMessage;
use App\Models\DeskThread;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Deletes away desk messages past their retention period, and conversations left empty. */
class PruneDeskMessages extends Command
{
    protected $signature = 'away-desk:prune';

    protected $description = 'Delete away desk messages older than the retention period';

    public function handle(): int
    {
        // Scheduled before the database was updated: nothing to do yet.
        if (! Schema::hasTable('desk_messages')) {
            return self::SUCCESS;
        }
        $before = now()->subDays(max(1, (int) config('away_desk.retention_days')));
        $deleted = DeskMessage::query()->where('created_at', '<', $before)->delete();
        DeskThread::query()->where('updated_at', '<', $before)->whereDoesntHave('messages')->delete();
        $this->info("Deleted: {$deleted}");

        return self::SUCCESS;
    }
}
