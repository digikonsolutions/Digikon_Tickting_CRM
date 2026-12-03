<?php

namespace App\Console\Commands;

use App\Models\TeamTask;
use App\Services\Team\TeamRepeats;
use Illuminate\Console\Command;

/** Each morning: a repeating team task whose due date has passed gets its next one. */
class RunTeamRepeats extends Command
{
    protected $signature = 'team:run-repeats';

    protected $description = 'Make the next task for recurring team tasks whose due date has passed';

    public function handle(TeamRepeats $repeats): int
    {
        $due = TeamTask::query()
            ->whereNotNull('repeat_every')->whereNull('parent_id')
            ->whereDate('due_date', '<', $repeats->today()->toDateString())
            // A list or space that has been put away makes nothing until it is restored.
            ->whereHas('list', fn ($q) => $q->whereNull('archived_at')->whereHas('space', fn ($s) => $s->whereNull('archived_at')))
            ->orderBy('id')->get();

        $made = 0;
        foreach ($due as $task) {
            // One task that fails must not stop the rest.
            $made += (int) rescue(fn (): bool => $repeats->makeNext($task) !== null, false);
        }

        $this->info("Made: {$made}");

        return self::SUCCESS;
    }
}
