<?php

namespace App\Console\Commands;

use App\Services\ProjectNextAction;
use App\Services\TicketNextAction;
use Illuminate\Console\Command;

/**
 * Once a day, for the agencies that set "Ask for an update" to Auto: a short note to the employee on each late project that
 * has not been asked about in the last day. Each one lands in Recent activity, where the owner can undo it.
 */
class RunProjectAutomation extends Command
{
    protected $signature = 'projects:automate';

    protected $description = 'Send the automatic update requests that agencies switched on';

    public function handle(ProjectNextAction $actions, TicketNextAction $tickets): int
    {
        $this->info('Update requests sent: '.$actions->runAuto());
        $this->info('Ticket update requests sent: '.$tickets->runAuto());

        return self::SUCCESS;
    }
}
