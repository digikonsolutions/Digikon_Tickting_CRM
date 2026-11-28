<?php

namespace App\Notifications;

/** A document or payslip was shared with the employee. */
class DocumentNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'document';
    }
}
