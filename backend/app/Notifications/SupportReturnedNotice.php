<?php

namespace App\Notifications;

/** An employee sent a support ticket back because it is not theirs: somebody has to assign it again. */
class SupportReturnedNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'employee_request';
    }
}
