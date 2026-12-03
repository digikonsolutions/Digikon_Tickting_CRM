<?php

namespace App\Notifications;

/** The monthly plan hours are used up and the plan has ended. */
class PlanHoursNotice extends TicketNotification
{
    public static function type(): string
    {
        return 'assignment';
    }
}
