<?php

namespace App\Notifications;

/** Confirmation of the employee's own check-in, check-out and break actions. Quiet by default (no email). */
class AttendanceActivityNotice extends TicketNotification
{
    public static function type(): string
    {
        return 'attendance_activity';
    }

    public function toArray(object $notifiable): array
    {
        return [...parent::toArray($notifiable), 'kind' => $this->payload['kind'] ?? null];
    }
}
