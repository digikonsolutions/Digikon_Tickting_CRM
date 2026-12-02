<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\DeskThread;
use App\Models\HoursRequest;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketEvent;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What needs an agency's attention today, read from the database by plain rules: no AI, nothing leaves the system and
 * reading it changes nothing. Support tickets are those with a type; the rest are project tickets.
 *
 * An owner reads their own agency only. A client reads only their own work: tickets they opened and the tickets of
 * their projects. Only what the agency can already open is used: internal comments and steps are never counted, and a
 * support ticket never names who on the staff has it.
 */
class DailySummary
{
    private const SUPPORT_FINISHED = ['resolved', 'closed', 'rejected'];

    private const PROJECT_FINISHED = ['done', 'cancelled'];

    private const OPEN_PROJECTS = ['scheduled', 'in_progress'];

    /**
     * The sections that have something in them, those waiting on the reader first.
     *
     * @return array{date: string, total: int, waiting_on_you: int, headline: string, sections: list<array<string, mixed>>}
     */
    public function build(User $viewer, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->setTimezone((string) config('app.timezone'))->startOfDay();

        $sections = array_values(array_filter([
            $this->section('desk', 'warning', true, 'Client messages waiting for your reply', $this->deskMessages($viewer)),
            $this->section('support_reply','warning', true, 'Support tickets waiting for your reply', $this->supportReply($viewer, $now)),
            $this->section('review', 'warning', true, 'Tickets waiting for your review or answer', $this->review($viewer)),
            $this->section('hours', 'warning', true, 'Requests for more hours to answer', $this->hoursRequests($viewer)),
            $this->section('confirm', 'info', true, 'Solved support tickets to confirm', $this->toConfirm($viewer)),
            $this->section('overdue', 'danger', false, 'Tickets past their due date', $this->overdue($viewer, $today)),
            $this->section('at_risk', 'warning', false, 'Projects that may miss their date', $this->atRisk($viewer, $today)),
            $this->section('plan', 'info', false, 'Your plan', $this->plan($viewer, $today)),
            $this->section('blocked', 'danger', false, 'Blocked tickets', $this->blocked($viewer)),
            $this->section('quiet', 'info', false, 'Tickets with no news lately', $this->quiet($viewer, $now)),
            $this->section('awaiting_schedule', 'info', false, 'Projects waiting for their dates', $this->awaitingSchedule($viewer)),
        ]));
        $total = array_sum(array_column($sections, 'count'));
        $waiting = array_sum(array_column(array_filter($sections, fn (array $s): bool => $s['waiting_on_you']), 'count'));

        return [
            'date' => $today->toDateString(),
            'total' => $total,
            'waiting_on_you' => $waiting,
            'headline' => match (true) {
                $total === 0 => 'All clear: nothing needs you right now.',
                $waiting === 0 => $total.' '.($total === 1 ? 'item' : 'items').' to keep an eye on. Nothing is waiting on you.',
                default => $waiting.' '.($waiting === 1 ? 'item is' : 'items are').' waiting on you, '.($total - $waiting).' more to keep an eye on.',
            },
            'sections' => $sections,
        ];
    }

    /** @return Builder<Ticket> */
    private function support(User $viewer): Builder
    {
        return Ticket::query()->where('agency_id', $viewer->agency_id)->whereNotNull('type')
            ->when($viewer->role === Role::AgencyClient, fn ($q) => $q->where(fn ($own) => $own->where('created_by', $viewer->id)->orWhere('submitted_by_id', $viewer->id)));
    }

    /** Unfinished tickets of the agency's open projects. @return Builder<Ticket> */
    private function projectTickets(User $viewer): Builder
    {
        return Ticket::query()->with(['agency', 'workItem.employee:id,name'])->whereNull('type')->where('agency_id', $viewer->agency_id)
            ->whereNotIn('status', self::PROJECT_FINISHED)
            ->whereHas('workItem', fn ($q) => $q->where('agency_id', $viewer->agency_id)->whereIn('status', self::OPEN_PROJECTS))
            ->when($viewer->role === Role::AgencyClient, fn ($q) => $q->where(fn ($own) => $own->where('created_by', $viewer->id)
                ->orWhereHas('workItem', fn ($w) => $w->where('client_id', $viewer->id))));
    }

    /**
     * Away desk conversations the owner has not seen to, urgent ones first. Only the owner reads the desk.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function deskMessages(User $viewer): Collection
    {
        if ($viewer->role !== Role::AgencyOwner || ! Schema::hasTable('desk_threads')) {
            return collect();
        }

        return DeskThread::query()->with('client:id,name')->where('agency_id', $viewer->agency_id)->where('needs_owner', true)
            ->orderByDesc('urgent')->orderBy('last_message_at')->orderBy('id')->get()
            ->map(fn (DeskThread $t): array => [
                'ref' => null, 'title' => $t->client?->name ?? 'Former client',
                'detail' => $t->urgent ? 'Urgent' : 'Waiting for your reply',
                'link' => "/agency/messages?thread={$t->id}",
            ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function supportReply(User $viewer, CarbonImmutable $now): Collection
    {
        return $this->support($viewer)->where('status', 'waiting_agency')->orderBy('waiting_since')->orderBy('id')->get()
            ->map(function (Ticket $t) use ($now): array {
                $since = $t->waiting_since ?? $t->updated_at;

                return $this->supportItem($t, 'Waiting '.$this->days((int) floor($since->diffInDays($now, true))).($t->waiting_reason ? ': '.$t->waiting_reason : ''));
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function toConfirm(User $viewer): Collection
    {
        return $this->support($viewer)->where('status', 'resolved')->orderBy('resolved_at')->orderBy('id')->get()
            ->map(fn (Ticket $t): array => $this->supportItem($t, 'Solved'.($t->resolved_at ? ' on '.$t->resolved_at->format('j M') : '').'. Confirm it or reopen it.'));
    }

    /** The same tickets the "waiting on you" filter lists. @return Collection<int, array<string, mixed>> */
    private function review(User $viewer): Collection
    {
        return $this->projectTickets($viewer)->whereIn('status', ['in_review', 'waiting_on_client'])->orderBy('updated_at')->orderBy('id')->get()
            ->map(fn (Ticket $t): array => $this->projectItem($t, $t->status === 'in_review' ? 'Ready for your review' : 'Waiting for your answer'));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function hoursRequests(User $viewer): Collection
    {
        $ids = $this->projectTickets($viewer)->pluck('tickets.id');

        return HoursRequest::query()->with(['ticket.agency', 'ticket.workItem.employee:id,name'])
            ->where('agency_id', $viewer->agency_id)->where('status', 'pending')->whereIn('ticket_id', $ids)->orderBy('id')->get()
            ->map(fn (HoursRequest $r): array => $this->projectItem($r->ticket, rtrim(rtrim(number_format((float) $r->hours, 2, '.', ''), '0'), '.').' more hours asked for'));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function overdue(User $viewer, CarbonImmutable $today): Collection
    {
        return $this->projectTickets($viewer)->whereNotNull('due_date')->whereDate('due_date', '<', $today->toDateString())->orderBy('due_date')->orderBy('id')->get()
            ->map(fn (Ticket $t): array => $this->projectItem($t, 'Due '.$t->due_date->format('j M')));
    }

    /**
     * Open projects due soon whose unfinished tickets need more hours than are scheduled before the due date. Looks
     * ahead, so a project already past its date is left to "overdue". Hours still needed are the estimate of each
     * unfinished ticket less the time logged on it.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function atRisk(User $viewer, CarbonImmutable $today): Collection
    {
        $until = $today->addDays(max(1, (int) config('daily_summary.risk_days')));
        $projects = WorkItem::query()->with('employee:id,name')->where('agency_id', $viewer->agency_id)->whereIn('status', self::OPEN_PROJECTS)
            ->where('awaiting_schedule', false)
            ->whereNotNull('due_date')->whereDate('due_date', '>=', $today->toDateString())->whereDate('due_date', '<=', $until->toDateString())
            ->when($viewer->role === Role::AgencyClient, fn ($q) => $q->where('client_id', $viewer->id))
            ->orderBy('due_date')->orderBy('id')->get();
        if ($projects->isEmpty()) {
            return collect();
        }
        $ids = $projects->pluck('id');
        $needed = Ticket::query()->whereIn('work_item_id', $ids)->whereNotIn('status', self::PROJECT_FINISHED)
            ->withSum('timeEntries as logged_minutes', 'minutes')->get(['id', 'work_item_id', 'estimated_hours'])
            ->groupBy('work_item_id')
            ->map(fn (Collection $tickets): float => (float) $tickets->sum(fn (Ticket $t): float => max(0.0, (float) $t->estimated_hours - (float) $t->logged_minutes / 60)));
        $planned = DB::table('work_item_allocations as al')->whereIn('al.work_item_id', $ids)->whereDate('al.work_date', '>=', $today->toDateString())
            ->selectRaw('al.work_item_id AS id, al.work_date AS d, al.hours AS hours')->get()->groupBy('id');

        return $projects->map(function (WorkItem $p) use ($needed, $planned): ?array {
            $due = $p->due_date->toDateString();
            $scheduled = (float) ($planned[$p->id] ?? collect())->filter(fn (object $row): bool => substr((string) $row->d, 0, 10) <= $due)->sum('hours');
            $short = round((float) ($needed[$p->id] ?? 0) - $scheduled, 2);
            if ($short <= 0.25) {
                return null;
            }

            return [
                'ref' => null, 'title' => $p->title,
                'detail' => ($p->employee?->name ? $p->employee->name.' · ' : '').'Due '.$p->due_date->format('j M').': about '.$this->hoursText($short).' more work than is scheduled',
                'link' => "/agency/projects/{$p->id}",
            ];
        })->filter()->values();
    }

    /**
     * What the owner's plan allows: hours booked this month against the plan, and a plan about to end. Owners only: it is
     * the owner's business.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function plan(User $viewer, CarbonImmutable $today): Collection
    {
        if ($viewer->role !== Role::AgencyOwner) {
            return collect();
        }
        $contract = app(AgencyContracts::class)->forAgency((int) $viewer->agency_id);
        if ($contract === null) {
            return collect();
        }
        $items = collect();
        $included = AgencyContracts::limits($contract)['hours'];
        if ($included !== null && $included > 0) {
            $booked = (float) app(AgencyInsights::class)->usage((int) $viewer->agency_id)['month_hours'];
            if ($booked >= $included * (float) config('daily_summary.plan_hours_warn')) {
                $items->push(['ref' => null, 'title' => 'Hours this month', 'detail' => $this->hoursText($booked).' booked of '.$this->hoursText($included).' in your plan', 'link' => '/agency/dashboard']);
            }
        }
        $days = AgencyContracts::daysRemaining($contract, $today);
        if ($days !== null && $days >= 0 && $days <= (int) config('daily_summary.plan_end_days')) {
            $items->push(['ref' => null, 'title' => 'Plan ending', 'detail' => $days === 0 ? 'Ends today' : 'Ends in '.$this->days($days), 'link' => '/agency/dashboard']);
        }

        return $items;
    }

    private function hoursText(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.').' h';
    }

    /** @return Collection<int, array<string, mixed>> */
    private function blocked(User $viewer): Collection
    {
        return $this->projectTickets($viewer)->with('detail')
            ->where(fn ($q) => $q->where('status', 'blocked')->orWhereHas('detail', fn ($d) => $d->where('blocked', true)))
            ->orderBy('id')->get()
            ->map(fn (Ticket $t): array => $this->projectItem($t, (string) ($t->detail?->blocked_reason ?: 'Marked as blocked')));
    }

    /**
     * Project tickets being worked on with no change the agency could see for the quiet period.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function quiet(User $viewer, CarbonImmutable $now): Collection
    {
        $limit = max(1, (int) config('daily_summary.quiet_days'));
        $tickets = $this->projectTickets($viewer)->whereIn('status', ['in_progress', 'changes_requested'])->where('updated_at', '<=', $now->subDays($limit))->orderBy('id')->get();
        $ids = $tickets->pluck('id');
        $comments = TicketComment::query()->whereIn('ticket_id', $ids)->where('is_internal', false)->selectRaw('ticket_id, max(created_at) as at')->groupBy('ticket_id')->pluck('at', 'ticket_id');
        $events = TicketEvent::query()->whereIn('ticket_id', $ids)->where('visibility', 'public')->whereNotNull('actor_id')->selectRaw('ticket_id, max(created_at) as at')->groupBy('ticket_id')->pluck('at', 'ticket_id');

        return $tickets->map(function (Ticket $t) use ($comments, $events, $now): array {
            $last = collect([$t->updated_at, $comments[$t->id] ?? null, $events[$t->id] ?? null])->filter()
                ->map(fn ($at): CarbonImmutable => CarbonImmutable::parse($at))->max();

            return ['ticket' => $t, 'days' => (int) floor($last->diffInDays($now, true))];
        })->filter(fn (array $row): bool => $row['days'] >= $limit)->sortByDesc('days')->values()
            ->map(fn (array $row): array => $this->projectItem($row['ticket'], 'No news for '.$this->days($row['days'])));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function awaitingSchedule(User $viewer): Collection
    {
        return WorkItem::query()->with('employee:id,name')->where('agency_id', $viewer->agency_id)->where('awaiting_schedule', true)
            ->whereIn('status', self::OPEN_PROJECTS)
            ->when($viewer->role === Role::AgencyClient, fn ($q) => $q->where('client_id', $viewer->id))
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (WorkItem $w): array => ['ref' => null, 'title' => $w->title, 'detail' => $w->employee?->name ?? 'No employee', 'link' => "/agency/projects/{$w->id}"]);
    }

    /** @return array<string, mixed> */
    private function supportItem(Ticket $ticket, string $detail): array
    {
        return ['ref' => $ticket->ref, 'title' => $ticket->title, 'detail' => $detail, 'link' => "/agency/support/{$ticket->ref}"];
    }

    /** @return array<string, mixed> */
    private function projectItem(Ticket $ticket, string $detail): array
    {
        $employee = $ticket->workItem?->employee?->name;

        return [
            'ref' => $ticket->key, 'title' => $ticket->title,
            'detail' => ($employee ? $employee.' · ' : '').$detail,
            'link' => $ticket->key ? "/tickets/{$ticket->key}" : "/agency/projects/{$ticket->work_item_id}",
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<string, mixed>|null
     */
    private function section(string $key, string $severity, bool $waitingOnYou, string $title, Collection $items): ?array
    {
        return $items->isEmpty() ? null : [
            'key' => $key, 'severity' => $severity, 'waiting_on_you' => $waitingOnYou, 'title' => $title, 'count' => $items->count(),
            'items' => $items->take(max(1, (int) config('daily_summary.items')))->values()->all(),
        ];
    }

    private function days(int $days): string
    {
        return $days === 0 ? 'less than a day' : $days.' '.($days === 1 ? 'day' : 'days');
    }
}
