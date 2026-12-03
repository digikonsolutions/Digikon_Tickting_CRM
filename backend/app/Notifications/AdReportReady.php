<?php

namespace App\Notifications;

/** Tells an agency owner that a month's ad results can be read. */
class AdReportReady extends TicketNotification
{
    public static function type(): string
    {
        return 'ad_report';
    }
}
