<?php

namespace App\Notifications;

use App\Support\MailBrand;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The scheduled project report: always in the app, by email unless the person turned "Project reports" email off. It
 * carries counts and project titles only, and a client's copy covers only their own projects, in plain words.
 */
class ProjectsReportNotice extends WorkReminder
{
    public static function type(): string
    {
        return 'projects_report';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brand = $this->brand($notifiable);
        $message = MailBrand::apply((new MailMessage)
            ->subject($this->payload['title'])
            ->greeting("Hello {$notifiable->name},"), $brand);
        foreach ($this->payload['lines'] ?? [] as $line) {
            $message->line($line);
        }

        return $message
            ->action('Open projects', rtrim((string) config('app.frontend_url'), '/').$this->payload['url_path'])
            ->line('You get this because "Project reports" email is on in your notification settings.');
    }
}