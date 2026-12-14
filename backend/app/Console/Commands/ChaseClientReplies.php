<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\TicketComment;
use App\Models\User;
use App\Notifications\TicketNeedsYourInput;
use App\Services\Conversation\ClientConversation;
use Illuminate\Console\Command;

/** A question to an agency that nobody answered: remind the agency once, then tell the account manager once. */
class ChaseClientReplies extends Command
{
    protected $signature = 'conversation:chase';

    protected $description = 'Remind agencies about unanswered questions and escalate to the account manager';

    public function handle(ClientConversation $conversation): int
    {
        $remindAfter = now()->subHours((int) config('conversation.remind_after_hours', 24));
        $escalateAfter = now()->subHours((int) config('conversation.escalate_after_hours', 48));

        $questions = TicketComment::query()
            ->whereNotNull('topic')->where('is_internal', false)->whereNull('escalated_at')->where('created_at', '<=', $remindAfter)
            ->whereHas('ticket', fn ($query) => $query->whereNotNull('work_item_id')->whereNotIn('status', ['done', 'cancelled']))
            ->with(['ticket.creator', 'user'])->orderByDesc('id')->get()->unique('ticket_id');

        foreach ($questions as $question) {
            $ticket = $question->ticket;
            $answered = TicketComment::query()->where('ticket_id', $ticket->id)->where('id', '>', $question->id)->where('is_internal', false)
                ->whereHas('user', fn ($query) => $query->whereIn('role', [Role::AgencyOwner->value, Role::AgencyClient->value, Role::AgencyMember->value]))->exists();
            if ($answered) {
                continue;
            }
            if ($question->reminded_at === null) {
                $agency = User::query()->where('agency_id', $ticket->agency_id)->where('role', Role::AgencyOwner->value)->where('is_active', true)->get()
                    ->push($ticket->creator?->role->isAgencyRole() ? $ticket->creator : null);
                $conversation->tell($agency, TicketNeedsYourInput::class, $ticket, 'A question is waiting for your answer',
                    "There is a question about {$ticket->key} that has not been answered yet.", '/tickets/'.$ticket->key);
                $question->forceFill(['reminded_at' => now()])->save();
            } elseif ($question->created_at <= $escalateAfter) {
                $conversation->tell($conversation->overseers($ticket), TicketNeedsYourInput::class, $ticket, 'No reply from the agency',
                    "The question on {$ticket->key} is still unanswered.", '/client-messages');
                $question->forceFill(['escalated_at' => now()])->save();
            }
        }

        return self::SUCCESS;
    }
}
