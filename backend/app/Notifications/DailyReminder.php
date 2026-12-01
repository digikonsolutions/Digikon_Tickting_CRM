<?php

namespace App\Notifications;

/** The daily summary and its follow-up reminders. In the app only: it never sends an email, whatever the preferences. */
class DailyReminder extends WorkReminder
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }
}
