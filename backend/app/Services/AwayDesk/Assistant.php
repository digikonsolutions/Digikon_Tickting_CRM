<?php

namespace App\Services\AwayDesk;

use App\Models\DeskThread;
use App\Models\User;
use App\Services\Assistant\Chat;
use App\Support\Words;

/**
 * What the away desk says to one client message, decided by plain rules (config/away_desk.php): an answer from the
 * client's own data, or taking a message. It changes no work and promises nothing.
 */
class Assistant
{
    public function __construct(private Chat $chat) {}

    /**
     * "forOwner" says the owner has to see to it. "details" says more is wanted, so the next message is an addition.
     *
     * @return array{kind: string, text: string, extra: array<string, mixed>|null, forOwner: bool, urgent: bool, details: bool}
     */
    public function reply(User $client, DeskThread $thread, string $message, string $team): array
    {
        $words = Words::of($message);
        $intent = $this->intent($words);

        if ($intent === 'urgent') {
            return $thread->urgent
                ? $this->take('urgent', 'I added this to your urgent message.', urgent: true)
                : $this->take('urgent', "Sorry about that. I marked this as urgent and alerted {$team}. I cannot promise a fix time. Which page or account is it, and since when?", urgent: true, details: true);
        }
        if ($intent === 'complaint') {
            return $this->take('complaint', "I am sorry to hear that. I saved your message for {$team} to reply.");
        }
        if ($intent === 'money_or_dates') {
            return $this->take('money_or_dates', "I cannot decide about prices, hours, contracts or dates. I saved your question for {$team}.");
        }
        if ($intent === 'person') {
            return $this->take('person', "I saved your message and asked {$team} to contact you. They are away now.");
        }
        if ($intent === 'request') {
            return $this->request($team);
        }

        $found = $this->chat->reply($client, $message);
        if ($found['answer'] !== null) {
            return $this->say('answer', $found['answer']['title'], ['answer' => $found['answer']]);
        }
        if ($found['reply'] === Chat::GREETING) {
            return $this->say('greeting', "Hello. {$team} is away. I can show your projects and tickets, or take a message for them.", ['suggestions' => $found['suggestions']]);
        }
        // The desk takes messages; creating something is done by the person, with the assistant or the screens.
        if ($found['reply'] === Chat::READ_ONLY || $found['flow'] !== null) {
            return $this->request($team);
        }
        if ($thread->awaiting_details) {
            return $this->take('details', 'Thank you, I added that to your message.');
        }

        return $this->take('message', "I saved your message for {$team}. If you meant one of these, pick it.", extra: ['suggestions' => $found['suggestions']]);
    }

    /** @param  list<string>  $words */
    public function intent(array $words): ?string
    {
        $asking = Words::containsPhrase($words, config('away_desk.question_words'));
        foreach (config('away_desk.intents') as $intent => $phrases) {
            if ($intent === 'request' && $asking) {
                continue;
            }
            if (Words::containsPhrase($words, $phrases)) {
                return $intent;
            }
        }

        return null;
    }

    private function request(string $team): array
    {
        return $this->take('request', "I saved your request for {$team}. It is not confirmed until they reply. Add any link, page or date that helps.", details: true);
    }

    /** @param  array<string, mixed>|null  $extra */
    private function take(string $kind, string $text, bool $urgent = false, bool $details = false, ?array $extra = null): array
    {
        return ['kind' => $kind, 'text' => $text, 'extra' => $extra, 'forOwner' => true, 'urgent' => $urgent, 'details' => $details];
    }

    /** @param  array<string, mixed>|null  $extra */
    private function say(string $kind, string $text, ?array $extra = null): array
    {
        return ['kind' => $kind, 'text' => $text, 'extra' => $extra, 'forOwner' => false, 'urgent' => false, 'details' => false];
    }
}
