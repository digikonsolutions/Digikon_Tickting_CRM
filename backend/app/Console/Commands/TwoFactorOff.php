<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Console\Command;

/** The way back in for someone who lost both the phone and the recovery codes. Run on the server only. */
class TwoFactorOff extends Command
{
    protected $signature = 'admin:two-factor-off {email}';

    protected $description = 'Turn off the second sign-in step for one account';

    public function handle(TwoFactor $codes): int
    {
        $user = User::query()->where('email', strtolower((string) $this->argument('email')))->first();
        if ($user === null) {
            $this->error('No such account.');

            return self::FAILURE;
        }
        $codes->disable($user);
        $this->info('The second sign-in step is off.');

        return self::SUCCESS;
    }
}
