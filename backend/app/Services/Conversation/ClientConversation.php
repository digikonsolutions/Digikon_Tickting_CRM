<?php

namespace App\Services\Conversation;

use App\Enums\Role;
use App\Models\AgencyProfile;
use App\Models\MessageCheck;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Notifications\TicketNeedsYourInput;
use App\Notifications\TicketStatusChanged;
use App\Services\ActivityLogger;
use App\Services\Support\SupportConversation;
use App\Services\TicketEventRecorder;
use App\Services\TicketNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The conversation between the people doing a project ticket and the agency it is for. It lives in the ticket's public
 * comments; this adds the contact-details check, the account manager's view and the queue of held messages.
 */
class ClientConversation
{
    public const TOPICS = ['need_information', 'need_access', 'need_file', 'clarify', 'problem', 'delay'];

    public const BLOCKED_MESSAGE = 'Not sent. Please remove contact details such as an email address, phone number, or chat or meeting link. Keep the conversation here; logins go in Share access.';

    public const REWORD_MESSAGE = 'This may contain contact details, so it cannot be sent with this step. Reword it, or send it as a message and the account manager will check it first.';

    public function __construct(
        private ContactGuard $guard,
        private TicketEventRecorder $recorder,
        private TicketNotifier $notifier,
    ) {}

    /** Only what our staff and agency people say to each other about project work is checked. The admin is the owner. */
    public function applies(User $author, Ticket $ticket, bool $internal = false): bool
    {
        return ! $internal && ! $ticket->usesLifecycle() && ($author->role === Role::Employee || $author->role->isAgencyRole());
    }

    public function managerId(Ticket $ticket): ?int
    {
        $id = AgencyProfile::query()->where('agency_id', $ticket->agency_id)->value('account_manager_id');

        return $id === null ? null : (int) $id;
    }

    public function isManager(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Employee && ! $ticket->usesLifecycle() && $this->managerId($ticket) === $user->id;
    }

    /** For messages that travel with something else (a workflow step, an upload, a review package): anything doubtful is refused. */
    public function screen(User $author, Ticket $ticket, string $field, string $source, ?string ...$texts): void
    {
        if (! $this->applies($author, $ticket)) {
            return;
        }
        $check = $this->guard->check(...$texts);
        if ($check['level'] === 'clear') {
            return;
        }
        $this->record($author, $ticket, implode("\n", array_filter($texts)), 'blocked', $check['reasons'], $source);

        throw ValidationException::withMessages([$field => $check['level'] === 'blocked' ? self::BLOCKED_MESSAGE : self::REWORD_MESSAGE]);
    }

    /**
     * A message typed into the conversation. Returns the comment, or null when it is waiting for the manager.
     */
    public function send(Ticket $ticket, User $author, string $body, bool $internal, ?string $topic): ?TicketComment
    {
        $topic = $internal || $author->role->isAgencyRole() ? null : $topic;
        if ($this->applies($author, $ticket, $internal)) {
            $check = $this->guard->check($body);
            if ($check['level'] === 'blocked') {
                $this->record($author, $ticket, $body, 'blocked', $check['reasons'], 'message');

                throw ValidationException::withMessages(['body' => self::BLOCKED_MESSAGE]);
            }
            if ($check['level'] === 'held') {
                $this->record($author, $ticket, $body, 'held', $check['reasons'], 'message', $topic);
                $this->tell($this->overseers($ticket)->reject(fn (User $user): bool => $user->id === $author->id), TicketNeedsYourInput::class, $ticket,
                    'Message waiting for your check', "{$author->name} wrote a message on {$ticket->key} that may contain contact details.", '/client-messages', $author);

                return null;
            }
        }

        return $this->post($ticket, $author, $body, $internal, $topic);
    }

    public function post(Ticket $ticket, User $author, string $body, bool $internal, ?string $topic = null): TicketComment
    {
        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $author->id,
            'body' => $body,
            'is_internal' => $internal,
            'topic' => $topic,
        ]);
        $this->recorder->record($ticket, 'comment', ['comment_id' => $comment->id], $author, $internal ? 'internal' : 'public');
        app(ActivityLogger::class)->ticketCommented($author, $ticket, $internal);
        app(SupportConversation::class)->afterComment($ticket, $author, $comment);

        return $comment->setRelation('user', $author);
    }

    public function decide(MessageCheck $check, User $by, bool $approve): void
    {
        abort_unless($check->status === 'pending', 422, 'This message has already been dealt with.');
        $check->forceFill(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now()])->save();
        $ticket = $check->ticket;
        if ($approve) {
            $check->forceFill(['comment_id' => $this->post($ticket, $check->user, $check->body, false, $check->topic)->id])->save();

            return;
        }
        $this->tell(collect([$check->user]), TicketStatusChanged::class, $ticket, 'Your message was not sent',
            "Your message on {$ticket->key} was not sent. Rewrite it without contact details.", '/tickets/'.$ticket->key, $by);
    }

    /** @return Collection<int, User> the account manager (when there is one) and the admins */
    public function overseers(Ticket $ticket): Collection
    {
        $manager = $this->managerId($ticket);

        return User::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('role', Role::Admin->value)->when($manager, fn ($inner) => $inner->orWhere('id', $manager)))
            ->get();
    }

    /** @param Collection<int, User> $users */
    public function tell(Collection $users, string $class, Ticket $ticket, string $title, string $body, string $path, ?User $actor = null): void
    {
        foreach ($users->filter()->unique('id') as $user) {
            $this->notifier->send($user, $class, [
                'ticket_id' => $ticket->id,
                'ticket_key' => $ticket->key,
                'title' => $title,
                'body' => $body,
                'url_path' => $path,
                'actor_name' => $actor?->name,
            ]);
        }
    }

    /** A form field that was refused, kept for the account manager. */
    public function logStopped(User $author, Ticket $ticket, string $body, array $reasons, string $source): void
    {
        $this->record($author, $ticket, $body, 'blocked', $reasons, $source);
    }

    private function record(User $author, Ticket $ticket, string $body, string $outcome, array $reasons, string $source, ?string $topic = null): void
    {
        MessageCheck::create([
            'ticket_id' => $ticket->id,
            'user_id' => $author->id,
            'body' => Str::limit($body, 10000, ''),
            'outcome' => $outcome,
            'reasons' => $reasons,
            'source' => $source,
            'topic' => $topic,
            'status' => $outcome === 'held' ? 'pending' : null,
        ]);
    }
}
