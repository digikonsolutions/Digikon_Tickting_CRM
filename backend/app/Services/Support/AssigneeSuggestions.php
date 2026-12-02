<?php

namespace App\Services\Support;

use App\Enums\Role;
use App\Models\AssigneeSuggestion;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Services\StaffTime;
use App\Services\TicketSuggestions;
use App\Support\TicketStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Suggests who on the staff should own a support ticket, and who should check it, by plain rules
 * (config/ticket_suggestions.php): no AI and nothing sent anywhere. A person still assigns. What was suggested for an
 * ownerless ticket and who then got it is kept, to show how often the suggestion is right.
 */
class AssigneeSuggestions
{
    private const FINISHED = ['resolved', 'closed', 'rejected'];

    private const LIMIT = 5;

    public function __construct(private StaffTime $staffTime, private TicketSuggestions $matching) {}

    /** @return array{suggestions: list<array<string, mixed>>, clear: bool, message: string|null, reviewer: array<string, mixed>|null, reviewer_message: string|null, record: array{decided: int, accepted: int}} */
    public function suggest(Ticket $ticket, User $actor): array
    {
        $people = User::query()->with(['employeeProfile', 'skills'])->where('role', Role::Employee->value)->where('is_active', true)->orderBy('id')->get();
        $ids = $people->pluck('id')->all();
        $time = $this->staffTime->look($people);
        $withAgency = EmployeeAssignment::query()->where('agency_id', $ticket->agency_id)->where('status', 'active')->pluck('employee_id')->flip();
        $load = $this->load($ticket, $ids);
        $similar = $this->similar($ticket, $ids);
        $text = $this->text($ticket);
        $rows = $people->map(fn (User $person): array => $this->score(
            $ticket, $person, $text, $withAgency->has($person->id), (int) ($similar[$person->id] ?? 0), $load->get($person->id), $time[$person->id],
        ))->sortBy([['score', 'desc'], ['id', 'asc']])->values();

        $first = $rows->first();
        $second = $rows->get(1);
        $clear = $first !== null && $first['matched'] > 0
            && ($second === null || $first['score'] - $second['score'] >= (int) config('ticket_suggestions.clear_lead'));

        $this->remember($ticket, $actor, $first['id'] ?? null);
        [$reviewer, $reviewerMessage] = $this->reviewer($ticket, $people, $load, $time, $ticket->assigned_to_id ?? $first['id'] ?? null);

        return [
            'suggestions' => $rows->take(self::LIMIT)->map(fn (array $row): array => array_diff_key($row, ['score' => 0, 'matched' => 0]))->values()->all(),
            'clear' => $clear,
            'message' => match (true) {
                $first === null => 'There is no active employee to suggest.',
                ! $clear => 'There is no single clear choice. Check the reasons and choose the one you want.',
                default => null,
            },
            'reviewer' => $reviewer,
            'reviewer_message' => $reviewerMessage,
            'record' => $this->record(),
        ];
    }

    /** Called when a ticket gets an owner: closes the open suggestion with what was actually chosen. */
    public function decided(Ticket $ticket): void
    {
        if ($ticket->assigned_to_id === null || ! Schema::hasTable('assignee_suggestions')) {
            return;
        }
        $open = AssigneeSuggestion::query()->where('ticket_id', $ticket->id)->whereNull('decided_at')->latest('id')->first();
        $open?->update([
            'chosen_user_id' => $ticket->assigned_to_id, 'decided_at' => now(),
            'accepted' => $open->suggested_user_id === $ticket->assigned_to_id,
        ]);
    }

    /** How many suggestions have been decided, and how many were taken as they were. @return array{decided: int, accepted: int} */
    public function record(): array
    {
        $decided = AssigneeSuggestion::query()->whereNotNull('decided_at');

        return ['decided' => (clone $decided)->count(), 'accepted' => $decided->where('accepted', true)->count()];
    }

    /** Only an ownerless ticket counts: looking again at an owned one is not a decision to measure. */
    private function remember(Ticket $ticket, User $actor, ?int $suggested): void
    {
        if ($ticket->assigned_to_id !== null || $suggested === null) {
            return;
        }
        AssigneeSuggestion::query()->updateOrCreate(
            ['ticket_id' => $ticket->id, 'decided_at' => null],
            ['requested_by_id' => $actor->id, 'suggested_user_id' => $suggested],
        );
    }

    /**
     * @param  array{open: int, urgent: int}|null  $load
     * @param  array{points: int, free: string, warnings: list<string>}  $time
     * @return array<string, mixed>
     */
    private function score(Ticket $ticket, User $person, string $text, bool $withAgency, int $similar, ?array $load, array $time): array
    {
        $points = config('ticket_suggestions.support.points');
        $reasons = [];
        $matched = 0;
        $team = in_array($ticket->service, (array) config('support.team_services'), true);

        if ($withAgency) {
            $matched += $points[$team ? 'team_same_agency' : 'same_agency'];
            $reasons[] = 'Already works with '.($ticket->agency?->name ?? 'this agency').'.';
        }
        [$skillPoints, $skillReason] = $this->matching->skillMatch($person, $text);
        $matched += $skillPoints;
        if ($skillReason !== null) {
            $reasons[] = $skillReason;
        }
        $department = $person->employeeProfile?->department;
        if ($department !== null && in_array($department, config("ticket_suggestions.support.departments.{$ticket->service}", []), true)) {
            $matched += $points[$team ? 'team_department' : 'department'];
            $reasons[] = 'Their department handles '.config("support.services.{$ticket->service}").'.';
        }
        if ($similar > 0) {
            $matched += min($points['similar_max'], $similar * $points['similar']);
            $reasons[] = 'Finished '.$similar.' similar '.($similar === 1 ? 'ticket' : 'tickets').' before.';
        }
        $capability = config("ticket_suggestions.support.team_capability.{$ticket->assigned_team}");
        if ($capability !== null && StaffCapability::has($person, $capability)) {
            $matched += $points['capability'];
            $reasons[] = 'Holds the '.str_replace('_', ' ', $capability).' capability this ticket needs.';
        }

        $open = $load['open'] ?? 0;
        $urgent = $load['urgent'] ?? 0;
        $score = $matched + $time['points'] + max($points['load_max'], $open * $points['open_ticket'] + $urgent * $points['urgent_ticket']);
        $reasons[] = $time['free'];
        $reasons[] = $open === 0 ? 'No open support tickets.' : $open.' open support '.($open === 1 ? 'ticket' : 'tickets').($urgent > 0 ? " ({$urgent} urgent)" : '').'.';

        return ['id' => $person->id, 'name' => $person->name, 'reasons' => $reasons, 'warnings' => $time['warnings'], 'score' => $score, 'matched' => $matched];
    }

    /**
     * For a ticket that needs a check: the least busy employee who may do QA and is not the owner.
     *
     * @param  Collection<int, User>  $people
     * @param  Collection<int, array{open: int, urgent: int}>  $load
     * @param  array<int, array{points: int, free: string, warnings: list<string>}>  $time
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function reviewer(Ticket $ticket, Collection $people, Collection $load, array $time, ?int $ownerId): array
    {
        if (! SupportWorkflow::qaRequired($ticket) || $ticket->reviewer_id !== null) {
            return [null, null];
        }
        $best = $people->filter(fn (User $p): bool => $p->id !== $ownerId && StaffCapability::has($p, 'qa'))
            ->sortBy(fn (User $p): array => [-$time[$p->id]['points'], $load->get($p->id)['open'] ?? 0, $p->id])->first();
        if ($best === null) {
            return [null, 'This ticket needs a QA check and no other employee has the QA capability. Check it yourself or give someone that capability.'];
        }

        return [['id' => $best->id, 'name' => $best->name, 'warnings' => $time[$best->id]['warnings']], null];
    }

    /** Everything written on the ticket, to match skills against. */
    private function text(Ticket $ticket): string
    {
        $details = collect((array) $ticket->details)->filter(fn ($value): bool => is_string($value))->implode(' ');

        return mb_strtolower(implode(' ', [
            $ticket->title, $ticket->description, $ticket->expected_result, $details,
            config("support.types.{$ticket->type}.label"), config("support.services.{$ticket->service}"),
        ]));
    }

    /**
     * Unfinished support tickets each person owns, apart from this one.
     *
     * @param  list<int>  $ids
     * @return Collection<int, array{open: int, urgent: int}>
     */
    private function load(Ticket $ticket, array $ids): Collection
    {
        return Ticket::query()->whereNotNull('type')->whereKeyNot($ticket->id)->whereIn('assigned_to_id', $ids)
            ->whereNotIn('status', self::FINISHED)
            ->selectRaw("assigned_to_id, count(*) as open_count, sum(case when priority = 'urgent' then 1 else 0 end) as urgent_count")
            ->groupBy('assigned_to_id')->toBase()->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->assigned_to_id => ['open' => (int) $row->open_count, 'urgent' => (int) $row->urgent_count]]);
    }

    /**
     * Finished tickets of the same service, or the same type when the ticket names no service.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function similar(Ticket $ticket, array $ids): array
    {
        return Ticket::query()->whereNotNull('type')->whereKeyNot($ticket->id)->whereIn('assigned_to_id', $ids)
            ->whereIn('status', ['resolved', 'closed'])
            ->when($ticket->service, fn ($q) => $q->where('service', $ticket->service), fn ($q) => $q->where('type', $ticket->type))
            ->selectRaw('assigned_to_id, count(*) as finished')->groupBy('assigned_to_id')
            ->pluck('finished', 'assigned_to_id')->all();
    }
}
