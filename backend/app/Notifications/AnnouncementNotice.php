<?php

namespace App\Notifications;

/** A new announcement or policy. */
class AnnouncementNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'announcement';
    }
}
