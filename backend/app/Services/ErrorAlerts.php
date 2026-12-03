<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells a person that something broke. The note names the kind of error and where in the code, never the message or the
 * request, which can carry personal data: the details are in the server log.
 */
class ErrorAlerts
{
    private const QUIET_MINUTES = 10;

    public function send(Throwable $error): void
    {
        $to = config('operations.error_email');
        if (! $to) {
            return;
        }
        // Sent at once, since a stopped worker may be the thing that broke. A failure here must never raise another.
        try {
            $where = str_replace(base_path().DIRECTORY_SEPARATOR, '', $error->getFile()).':'.$error->getLine();
            if (! Cache::add('error-alert:'.sha1($error::class.$where), true, now()->addMinutes(self::QUIET_MINUTES))) {
                return;
            }
            $this->mail((string) $to, 'Something went wrong in '.config('app.name'), "Kind: ".$error::class."\nWhere: {$where}\nWhen: ".now()->toDateTimeString()." UTC\nEnvironment: ".app()->environment()."\n\nThe details are in the server log. The same error is not reported again for ".self::QUIET_MINUTES.' minutes.');
        } catch (Throwable) {
            // Nothing more can be done from here.
        }
    }

    public function mail(string $to, string $subject, string $body): void
    {
        Mail::raw($body, fn ($message) => $message->to($to)->subject($subject));
    }
}
