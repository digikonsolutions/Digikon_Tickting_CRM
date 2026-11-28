<?php

namespace App\Notifications;

/** A request was sent, answered, decided or is waiting too long. */
class EmployeeRequestNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'employee_request';
    }
}
