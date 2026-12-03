<?php

namespace App\Notifications;

/**
 * Away desk news: a client's message for the owner, or the owner's reply for the client. In the app always; by email
 * only for an urgent message, and only when the owner asked for that in the away desk settings.
 */
class DeskNotice extends TicketNotification
{
    /** @param  array{title: string, body: string, url_path: string}  $payload */
    public function __construct(array $payload, public bool $email = false)
    {
        parent::__construct($payload + ['action_text' => 'Open messages']);
    }

    public static function type(): string
    {
        return 'away_desk';
    }

    public function via(object $notifiable): array
    {
        if (! $notifiable->is_active) {
            return [];
        }

        return $this->email ? ['database', 'mail'] : ['database'];
    }
}
