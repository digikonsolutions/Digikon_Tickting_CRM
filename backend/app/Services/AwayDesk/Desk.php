<?php

namespace App\Services\AwayDesk;

use App\Enums\Role;
use App\Models\DeskMessage;
use App\Models\DeskThread;
use App\Models\User;
use App\Notifications\DeskNotice;
use App\Services\AgencyBrandingPresenter;
use App\Services\Support\SecretScanner;
use Illuminate\Support\Facades\DB;

/**
 * The away desk: one conversation between an agency and each of its clients. A client's message is always saved (unless
 * it holds a password or key). The assistant replies only while the owner is away and has not been writing in that
 * conversation. Urgent messages alert the owner at once.
 */
class Desk
{
    public const NOT_KEPT = '[Not kept: it looked like a password or key]';

    public const SECRET_REPLY = 'That looked like a password or key, so I did not keep it. Please do not send passwords here; write again without it.';

    public function __construct(private Availability $availability, private Assistant $assistant, private SecretScanner $secrets) {}

    public function thread(User $client): DeskThread
    {
        return DeskThread::query()->firstOrCreate(['agency_id' => $client->agency_id, 'client_id' => $client->id]);
    }

    /** A message from a client. */
    public function receive(User $client, string $text): void
    {
        $text = trim($text);
        $settings = $this->availability->settings($client->agency_id);
        $away = $this->availability->isAway($settings);
        $thread = $this->thread($client);

        if ($this->secrets->scan($text) !== []) {
            $this->add($thread, 'client', self::NOT_KEPT, $client);
            $this->add($thread, 'bot', self::SECRET_REPLY, kind: 'secret');

            return;
        }

        $alert = DB::transaction(function () use ($client, $text, $thread, $away): ?string {
            $thread = DeskThread::query()->lockForUpdate()->findOrFail($thread->id);
            $this->add($thread, 'client', $text, $client);
            $silent = ! $away || ($thread->bot_quiet_until !== null && $thread->bot_quiet_until->isFuture());
            if ($silent) {
                // The owner is there, or is handling this one: nothing is said, but an urgent message still alerts.
                $urgent = $this->assistant->intent(\App\Support\Words::of($text)) === 'urgent';
                $reply = ['forOwner' => true, 'urgent' => $urgent, 'details' => false];
            } else {
                $reply = $this->assistant->reply($client, $thread, $text, $this->teamName($client));
                $this->add($thread, 'bot', $reply['text'], kind: $reply['kind'], extra: $reply['extra']);
            }

            $newForOwner = $reply['forOwner'] && ! $thread->needs_owner;
            $alertDue = $reply['urgent'] && ($thread->last_alert_at === null || $thread->last_alert_at->lte(now()->subMinutes((int) config('away_desk.alert_gap_minutes'))));
            $thread->update([
                'needs_owner' => $thread->needs_owner || $reply['forOwner'],
                'urgent' => $thread->urgent || $reply['urgent'],
                'awaiting_details' => $reply['details'],
                'last_alert_at' => $alertDue ? now() : $thread->last_alert_at,
            ]);

            return $alertDue ? 'urgent' : ($newForOwner ? 'message' : null);
        });

        if ($alert !== null) {
            $this->tellOwners($client, $thread, $alert === 'urgent', $settings->email_urgent);
        }
    }

    /** The owner writes to a client. The assistant then stays out of this conversation for a while. */
    public function ownerReply(User $owner, DeskThread $thread, string $text): void
    {
        $this->add($thread, 'owner', trim($text), $owner);
        $thread->update([
            'needs_owner' => false, 'urgent' => false, 'awaiting_details' => false,
            'bot_quiet_until' => now()->addHours((int) config('away_desk.quiet_hours_after_reply')),
        ]);
        // Loaded whole: whether a person may be notified depends on their account.
        $client = User::query()->find($thread->client_id);
        if ($client !== null) {
            rescue(fn () => $client->notify(new DeskNotice([
                'title' => 'You have a reply', 'body' => $this->teamName($client).' replied to your message.', 'url_path' => '/agency/messages',
            ])));
        }
    }

    /** The owner has seen to it: nothing is waiting, and the assistant may answer here again. */
    public function done(DeskThread $thread): void
    {
        $thread->update(['needs_owner' => false, 'urgent' => false, 'awaiting_details' => false, 'bot_quiet_until' => null]);
    }

    /**
     * The latest messages of a conversation, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function messages(DeskThread $thread): array
    {
        return $thread->messages()->with('author:id,name')->orderByDesc('id')->limit((int) config('away_desk.shown_messages'))->get()->reverse()->values()
            ->map(fn (DeskMessage $m): array => [
                'id' => $m->id,
                'from' => $m->sender,
                'name' => $m->sender === 'bot' ? 'Assistant' : $m->author?->name,
                'text' => $m->body,
                'answer' => $m->extra['answer'] ?? null,
                'suggestions' => $m->extra['suggestions'] ?? [],
                'at' => $m->created_at->toIso8601String(),
            ])->all();
    }

    public function teamName(User $person): string
    {
        return $person->agency ? AgencyBrandingPresenter::displayName($person->agency) : 'the team';
    }

    /** @param  array<string, mixed>|null  $extra */
    private function add(DeskThread $thread, string $sender, string $body, ?User $author = null, ?string $kind = null, ?array $extra = null): void
    {
        $thread->messages()->create(['sender' => $sender, 'user_id' => $author?->id, 'kind' => $kind, 'body' => $body, 'extra' => $extra]);
        $thread->forceFill(['last_message_at' => now()])->save();
    }

    private function tellOwners(User $client, DeskThread $thread, bool $urgent, bool $email): void
    {
        $owners = User::query()->where('agency_id', $client->agency_id)->where('role', Role::AgencyOwner->value)->where('is_active', true)->get();
        $payload = [
            'title' => $urgent ? "Urgent message from {$client->name}" : "New message from {$client->name}",
            'body' => $urgent ? "{$client->name} reported something urgent." : "{$client->name} is waiting for your reply.",
            'url_path' => "/agency/messages?thread={$thread->id}",
        ];
        foreach ($owners as $owner) {
            // A failed delivery never loses the client's message.
            rescue(fn () => $owner->notify(new DeskNotice($payload, $urgent && $email)));
        }
    }
}
