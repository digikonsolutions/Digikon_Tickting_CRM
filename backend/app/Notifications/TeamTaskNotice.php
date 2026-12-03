<?php

namespace App\Notifications;

/** A team task was given to someone, got blocked, or is waiting for review. Internal only. */
class TeamTaskNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'team_task';
    }
}
