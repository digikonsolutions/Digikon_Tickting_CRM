<?php

namespace App\Console\Commands;

use App\Services\ErrorAlerts;
use Illuminate\Console\Command;

/** Proves that an error note would reach a person. */
class TestErrorAlert extends Command
{
    protected $signature = 'alerts:test';

    protected $description = 'Send a test note to the error alert address';

    public function handle(ErrorAlerts $alerts): int
    {
        $to = config('operations.error_email');
        if (! $to) {
            $this->error('Set ERROR_ALERT_EMAIL first.');

            return self::FAILURE;
        }
        $alerts->mail((string) $to, 'Test note from '.config('app.name'), 'If you can read this, error notes will reach you.');
        $this->info('Sent to the error alert address.');

        return self::SUCCESS;
    }
}
