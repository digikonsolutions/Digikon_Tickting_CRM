<?php

namespace App\Console\Commands;

use App\Models\EmployeeRequest;
use App\Services\RequestDesk;
use Illuminate\Console\Command;

/** Tells the assigned administrator about a request whose reply date passed: once a day until it is answered. */
class RemindEmployeeRequests extends Command
{
    protected $signature = 'requests:remind';

    protected $description = 'Remind administrators about employee requests that are past their reply date';

    public function handle(RequestDesk $desk): int
    {
        $due = EmployeeRequest::query()->with(['user', 'assignee'])->where('status', 'open')->whereNotNull('due_at')->where('due_at', '<', now())
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhere('reminded_at', '<=', now()->subDay()))->limit(200)->get();
        foreach ($due as $row) {
            // An administrator who left no longer owns anything.
            if (! $row->assignee?->is_active) {
                $row->assignee_id = $desk->nextAssignee()?->id;
                $row->unsetRelation('assignee');
            }
            $row->reminded_at = now();
            $row->timestamps = false;
            $row->save();
            $desk->tellAdmin($row, 'A request is waiting for your reply');
        }
        $this->info("Reminded about {$due->count()} request(s).");

        return self::SUCCESS;
    }
}
