<?php

namespace App\Notifications;

/** Says only that there is something to read in a private report. It never carries a name, a subject or any text. */
class PrivateReportNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'private_report';
    }
}
