<?php

namespace App\Console\Commands;

use App\Http\Controllers\Team\TeamTaskController;
use App\Models\TeamTask;
use App\Services\Team\TeamTasks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Empties the team tasks trash: what was deleted more than the keeping time ago goes for good, with its files. */
class PurgeTeamTrash extends Command
{
    protected $signature = 'team:purge-trash {--dry-run : Show how many would be removed without removing them}';

    protected $description = 'Remove team tasks that have been in the trash for too long';

    public function handle(): int
    {
        // A subtask that went with its task is removed with it, so only tasks and subtasks deleted on their own count here.
        $old = TeamTask::onlyTrashed()->where('deleted_at', '<', now()->subDays(TeamTaskController::KEEP_DAYS))
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereIn('parent_id', TeamTask::query()->select('id')))
            ->with('list')->get();
        if ($this->option('dry-run')) {
            $this->line("Would remove: {$old->count()}");

            return self::SUCCESS;
        }

        $spaces = [];
        foreach ($old as $task) {
            $spaces[] = $task->list->team_space_id;
            DB::transaction(function () use ($task): void {
                // Files have no database link to the task, so they are removed here; the rest follows the task.
                $task->files->concat(TeamTask::withTrashed()->where('parent_id', $task->id)->get()->flatMap->files)->each->delete();
                $task->forceDelete();
            });
        }
        foreach (array_unique($spaces) as $spaceId) {
            app(TeamTasks::class)->dropUnusedTags($spaceId);
        }
        $this->line("Removed: {$old->count()}");

        return self::SUCCESS;
    }
}