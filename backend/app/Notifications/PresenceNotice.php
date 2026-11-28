<?php

namespace App\Notifications;

/** A question about presence, or a formal notice. */
class PresenceNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'presence';
    }
}
