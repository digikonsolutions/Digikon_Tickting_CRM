<?php

namespace App\Notifications;

use App\Support\MailBrand;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The owner's Monday digest. Always in the app; by email only when the owner turned "Weekly digest" email on. The
 * email carries the same sentences plus last week's numbers against the week before, under the agency's own brand.
 * Counts only, no AI, no names.
 */
class WeeklyDigestNotice extends WorkReminder
{
    public static function type(): string
    {
        return 'weekly_digest';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brand = $this->brand($notifiable);
        $message = MailBrand::apply((new MailMessage)
            ->subject('Your week at '.($brand['name'] ?? 'Digikon Solutions'))
            ->greeting("Hello {$notifiable->name},"), $brand);

        foreach ($this->payload['lines'] ?? [] as $line) {
            $message->line($line);
        }
        if (($this->payload['numbers'] ?? []) !== []) {
            $message->line('**Last 7 days, against the 7 days before:**');
            foreach ($this->payload['numbers'] as $number) {
                $message->line("- {$number}");
            }
        }

        return $message
            ->action('Open your reports', rtrim((string) config('app.frontend_url'), '/').'/agency/reports')
            ->line('You get this email because "Weekly digest" email is on in your notification settings.');
    }
}
