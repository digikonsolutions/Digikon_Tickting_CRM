<?php

namespace App\Notifications;

/** An administrator shared feedback with an employee. Sent under the company's own name. */
class CompanyFeedbackNotice extends CompanyNotice
{
    public static function type(): string
    {
        return 'feedback';
    }
}
