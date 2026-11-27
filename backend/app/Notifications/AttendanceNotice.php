<?php

namespace App\Notifications;

/**
 * Attendance and leave news that matters: a missed check-out, a reminder, a correction or leave request and its decision.
 * Stored with an optional `dedupe_key` so the scheduler can never send the same reminder twice.
 */
class AttendanceNotice extends TicketNotification
{
    public static function type(): string
    {
        return 'attendance';
    }

    public function toArray(object $notifiable): array
    {
        return [
            ...parent::toArray($notifiable),
            'kind' => $this->payload['kind'] ?? null,
            'dedupe_key' => $this->payload['dedupe_key'] ?? null,
        ];
    }

    public function toMail(object $notifiable): \Illuminate\Notifications\Messages\MailMessage
    {
        $payload = [...$this->payload, 'action_text' => $this->payload['action_text'] ?? 'Open attendance'];
        $this->payload = $payload;

        return parent::toMail($notifiable);
    }
}
