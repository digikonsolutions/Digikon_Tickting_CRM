<?php

namespace App\Notifications;

/**
 * Something between the company and its own people: attendance, requests, documents, announcements, notices and
 * private reports. Always sent under the Digikon name: under an agency's brand an employee could think the agency
 * sees it.
 */
abstract class CompanyNotice extends TicketNotification
{
    protected function brand(object $notifiable): ?array
    {
        return null;
    }
}
