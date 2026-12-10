<?php

namespace App\Services\Assistant;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketAccess;
use App\Support\TicketStatus;

/**
 * "Where is ticket ABC-12?" for agency owners and clients. The ticket must be one the person may open, and a client is
 * answered about their own work only. A ticket that is not theirs reads exactly like one that does not exist. A support
 * ticket never names who on the staff has it.
 */
class TicketLookup extends AnswerSet
{
    /** Project ticket statuses in the agency's words; support tickets use TicketStatus. */
    private const PROJECT_STATUS = [
        'todo' => 'To do', 'in_progress' => 'In progress', 'in_review' => 'Waiting for review', 'changes_requested' => 'Changes requested',
        'blocked' => 'Blocked', 'waiting_on_client' => 'Waiting for the client', 'done' => 'Done', 'cancelled' => 'Cancelled',
    ];

    public function __construct(private TicketAccess $access) {}

    public function questions(User $user): array
    {
        return [];
    }

    public function answer(string $key, User $user, array $params): ?array
    {
        $reference = mb_strtoupper($key);
        $ticket = $this->find($user, $reference);

        if ($ticket === null) {
            return ['title' => "Ticket {$reference}", 'blocks' => [], 'empty_message' => "I could not find ticket {$reference} among the tickets you can see."];
        }

        return $ticket->usesLifecycle() ? $this->support($ticket) : $this->project($ticket, $user);
    }

    private function find(User $user, string $reference): ?Ticket
    {
        [$prefix, $number] = explode('-', $reference, 2) + [1 => ''];
        $ownPrefix = mb_strtoupper((string) $user->agency?->ticket_prefix);

        // An employee opens only the tickets on projects they are assigned to.
        if ($user->role === Role::Employee) {
            $ticket = Ticket::query()->with(['agency', 'workItem.employee:id,name'])
                ->whereHas('workItem', fn ($w) => $w->where('employee_id', $user->id))
                ->where(fn ($q) => $q->where('ref', $reference)
                    ->orWhere(fn ($project) => $project->whereNull('type')->where('number', (int) $number)->whereHas('agency', fn ($a) => $a->where('ticket_prefix', $prefix))))
                ->first();

            return $ticket !== null && $this->access->canView($user, $ticket) ? $ticket : null;
        }

        $ticket = Ticket::query()->with(['agency', 'workItem.employee:id,name'])
            ->where('agency_id', $user->agency_id)
            ->where(function ($q) use ($reference, $prefix, $number, $ownPrefix): void {
                $q->where('ref', $reference);
                if ($prefix === $ownPrefix) {
                    $q->orWhere(fn ($project) => $project->whereNull('type')->where('number', (int) $number));
                }
            })
            ->when($user->role === Role::AgencyClient, fn ($q) => $q->where(fn ($own) => $own->where('created_by', $user->id)
                ->orWhere('submitted_by_id', $user->id)
                ->orWhereHas('workItem', fn ($w) => $w->where('client_id', $user->id))))
            ->first();

        return $ticket !== null && $this->access->canView($user, $ticket) ? $ticket : null;
    }

    private function support(Ticket $ticket): array
    {
        $status = TicketStatus::lifecycle($ticket->status);

        return [
            'title' => "{$ticket->ref} · {$ticket->title}",
            'blocks' => array_values(array_filter([
                $this->stats('Support ticket', [
                    ['label' => 'Status', 'value' => TicketStatus::label($ticket->status)],
                    ['label' => 'Priority', 'value' => config("support.priorities.{$ticket->priority}.label", ucfirst((string) $ticket->priority))],
                    ['label' => 'Opened', 'value' => $this->date((string) $ticket->created_at) ?? '—'],
                ]),
                $status === 'waiting_agency' && $ticket->waiting_reason ? $this->text('Waiting for you: '.$ticket->waiting_reason, 'warning') : null,
                $this->listBlock('Open it', [['title' => $ticket->ref, 'subtitle' => $ticket->title, 'href' => "/agency/support/{$ticket->ref}"]]),
            ])),
        ];
    }

    private function project(Ticket $ticket, User $viewer): array
    {
        $late = $ticket->due_date !== null && ! in_array($ticket->status, ['done', 'cancelled'], true) && $ticket->due_date->toDateString() < $this->today()->toDateString();

        return [
            'title' => "{$ticket->key} · {$ticket->title}",
            'blocks' => [
                $this->stats('Project ticket', [
                    ['label' => 'Status', 'value' => self::PROJECT_STATUS[$ticket->status] ?? TicketStatus::label($ticket->status)],
                    $viewer->role === Role::Employee
                        ? ['label' => 'Agency', 'value' => \App\Support\StaffPrivacy::agencyName($ticket->agency, $viewer) ?? '—']
                        : ['label' => 'Employee', 'value' => $ticket->workItem?->employee?->name ?? 'None yet'],
                    ['label' => 'Due', 'value' => $this->date($ticket->due_date?->toDateString()) ?? 'No date', 'tone' => $late ? 'danger' : null, 'hint' => $late ? 'Past its due date' : null],
                    ['label' => 'Project', 'value' => $ticket->workItem?->title ?? '—'],
                ]),
                $this->listBlock('Open it', [['title' => $ticket->key, 'subtitle' => $ticket->title, 'href' => "/tickets/{$ticket->key}"]]),
            ],
        ];
    }
}
