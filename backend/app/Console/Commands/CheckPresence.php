<?php

namespace App\Console\Commands;

use App\Services\Presence;
use Illuminate\Console\Command;

/** Compares attendance with activity. Does nothing while PRESENCE_MODE is off. */
class CheckPresence extends Command
{
    protected $signature = 'presence:check';

    protected $description = 'Compare attendance with computer activity and record the differences';

    public function handle(Presence $presence): int
    {
        $this->info("Presence mode {$presence->mode()}: {$presence->sweep()} case(s) changed.");

        return self::SUCCESS;
    }
}
