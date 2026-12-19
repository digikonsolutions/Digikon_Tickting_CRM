<?php

namespace App\Services;

use App\Models\ProjectAction;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\WorkReminder;
use Illuminate\Support\Facades\DB;

/**
 * The one thing an agency owner should do about a ticket, chosen by rules (no AI) from its schedule (TicketHealth):
 *  1. waiting on the owner (in review, or needing an answer)  -> open it (the owner is the bottleneck);
 *  2. late or stuck, someone is on the project               -> ask them for an update (one click, once a day, note read first);
 *  3. late or stuck, nobody is on the project                -> open the project to put someone on it;
 *  4. due soon and not started, or hours nearly used          -> open the ticket.
 * A ticket with nothing to do gets null. `kind` is "apply" (a button that does something), "link" (opens a screen) or "done"
 * (already asked today, shown as a note). Asks are logged in the same action log as projects (type ask_ticket_update), so
 * the activity feed and undo cover them, and a project's own "ask for an update" is not blocked by a ticket's.
 */
class TicketNextAction
{
    public const ASK_UPDATE = 'ask_ticket_update';

    /** @param  iterable<Ticket>  $tickets  with workItem.employee loaded
     * @param  array<int, array<string, mixed>>  $health  by ticket id
     * @return array<int, array<string, mixed>|null> by ticket id */
    public function forMany(iterable $tickets, array $health): array
    {
        $tickets = collect($tickets);
        if ($tickets->isEmpty()) {
            return [];
        }
        $asked = ProjectAction::query()->whereIn('work_item_id', $tickets->pluck('work_item_id')->unique()->all())->where('type', self::ASK_UPDATE)->whereNull('undone_at')
            ->where('created_at', '>=', now()->subHours(ProjectNextAction::COOLDOWN_HOURS))->get(['payload', 'created_at'])
            ->groupBy(fn (ProjectAction $a) => (int) ($a->payload['ticket_id'] ?? 0))->map(fn ($rows) => $rows->max('created_at'));
        $mode = ProjectAutomation::for(\App\Models\Agency::query()->find($tickets->first()->agency_id))['ticket_ask'];

        return $tickets->mapWithKeys(fn (Ticket $ticket): array => [$ticket->id => $this->choose($ticket, $health[$ticket->id] ?? TicketHealth::of($ticket), $asked[$ticket->id] ?? null, $mode)])->all();
    }

    /** @return array<string, mixed>|null */
    public function choose(Ticket $ticket, array $health, mixed $askedAt, string $askMode = 'ask'): ?array
    {
        if (($health['state'] ?? null) === null) {
            return null;
        }
        $key = (string) $ticket->key;
        if (($health['reason'] ?? null) === 'waiting_on_you') {
            $days = (int) ($health['days'] ?? 0);

            return ['key' => 'review_ticket', 'kind' => 'link', 'label' => 'Review it', 'detail' => $days > 0 ? 'Waiting on you for '.$days.' '.($days === 1 ? 'day' : 'days') : 'Waiting on you since today', 'to' => '/tickets/'.$key];
        }
        if (in_array($health['state'], ['late', 'stuck'], true)) {
            $employee = $ticket->workItem?->employee;
            if ($employee === null || ! $employee->is_active) {
                return ['key' => 'assign_someone', 'kind' => 'link', 'label' => 'Put someone on it', 'detail' => 'Nobody is on the project', 'to' => '/agency/projects/'.$ticket->work_item_id];
            }
            if ($askMode === 'off') {
                return ['key' => 'open_ticket', 'kind' => 'link', 'label' => 'Open the ticket', 'detail' => ucfirst(self::behind($health)), 'to' => '/tickets/'.$key];
            }
            $first = explode(' ', trim((string) $employee->name))[0];
            if ($askedAt !== null) {
                return ['key' => self::ASK_UPDATE, 'kind' => 'done', 'label' => 'Asked '.$first.' for an update', 'detail' => \Carbon\CarbonImmutable::parse($askedAt)->diffForHumans(), 'at' => \Carbon\CarbonImmutable::parse($askedAt)->toISOString()];
            }

            return ['key' => self::ASK_UPDATE, 'kind' => 'apply', 'label' => 'Ask '.$first.' for an update', 'detail' => 'Review the note, then send it to '.$first, 'action' => 'ask_update', 'note' => self::plainNote(self::label($ticket), $health), 'to_name' => $first];
        }
        if (($health['reason'] ?? null) === 'due_soon_not_started') {
            return ['key' => 'open_ticket', 'kind' => 'link', 'label' => 'Check it has started', 'detail' => 'Due soon and not started', 'to' => '/tickets/'.$key];
        }
        if (($health['reason'] ?? null) === 'hours_nearly_used') {
            return ['key' => 'review_hours', 'kind' => 'link', 'label' => 'Review the hours', 'detail' => (int) $health['percent'].'% of the estimated hours used', 'to' => '/tickets/'.$key];
        }

        return null;
    }

    /** What to call a ticket in a note: its key, or its number if it has none yet. */
    public static function label(Ticket $ticket): string
    {
        return (string) ($ticket->key ?: 'ticket #'.$ticket->id);
    }

    /** "3 days past its due date", "no update for 9 days". */
    public static function behind(array $health): string
    {
        $days = (int) ($health['days'] ?? 0).' '.((int) ($health['days'] ?? 0) === 1 ? 'day' : 'days');

        return match ($health['reason'] ?? null) {
            'past_due' => $days.' past its due date',
            'stuck' => 'no update for '.$days,
            default => 'behind schedule',
        };
    }

    /** The note sent when the owner does not write their own. */
    public static function plainNote(string $key, array $health): string
    {
        $what = ($health['reason'] ?? null) === 'stuck' ? 'has had '.self::behind($health) : 'is '.self::behind($health);

        return $key.' '.$what.'. Please add a note on the ticket, or tell your manager what is needed to finish it.';
    }

    /**
     * Send the "ask for an update" note to the employee on the ticket's project: in-app, and by email if they allow it.
     * What the owner read and may have changed is sent exactly as written. At most once a day per ticket.
     *
     * @return array{applied: bool, at: string}
     */
    public function askForUpdate(Ticket $ticket, User $owner, ?string $custom = null, bool $auto = false): array
    {
        $recent = ProjectAction::query()->where('work_item_id', $ticket->work_item_id)->where('type', self::ASK_UPDATE)->whereNull('undone_at')
            ->where('payload->ticket_id', $ticket->id)->where('created_at', '>=', now()->subHours(ProjectNextAction::COOLDOWN_HOURS))->latest('created_at')->first();
        if ($recent !== null) {
            return ['applied' => false, 'at' => $recent->created_at->toISOString()];
        }
        $employee = $ticket->workItem?->employee;
        abort_unless($employee !== null && $employee->is_active, 422, 'This ticket has no active employee to ask.');

        $health = TicketHealth::of($ticket);
        $written = $custom !== null && trim($custom) !== '';
        // What the owner saw and may have changed is sent exactly as written. Otherwise the plain sentence, or AI's if chosen
        // (never in the automatic run: it must not spend credit).
        $body = $written ? trim($custom) : null;
        if ($body === null && ! $auto && ProjectAutomation::for($owner->agency)['ticket_ai_notes']) {
            $body = app(\App\Services\Ai\ProjectAlerts::class)->ticketNote($owner, $ticket, self::behind($health));
        }
        $ai = $body !== null && ! $written;
        $body ??= self::plainNote(self::label($ticket), $health);
        $channels = app(NotificationPreferences::class)->channelsFor($employee, 'reminder');
        $action = ProjectAction::create(['agency_id' => $ticket->agency_id, 'work_item_id' => $ticket->work_item_id, 'user_id' => $auto ? null : $owner->id, 'type' => self::ASK_UPDATE,
            'payload' => ['to' => $employee->id, 'ticket_id' => $ticket->id, 'ticket_key' => self::label($ticket), 'reason' => $health['reason'], 'auto' => $auto, 'ai' => $ai, 'custom' => $written, 'note' => $body, 'channels' => $channels]]);
        $employee->notifyNow(new WorkReminder([
            'kind' => 'owner_update_request', 'dedupe_key' => 'ask_update:'.$action->id,
            'title' => 'An update is requested on '.self::label($ticket).' "'.$ticket->title.'"',
            'body' => $body,
            'project_id' => $ticket->work_item_id, 'ticket_id' => $ticket->id, 'url_path' => '/my-work', 'actor_name' => $owner->agency?->name,
        ]));

        return ['applied' => true, 'at' => $action->created_at->toISOString(), 'to' => $employee->name, 'note' => $body, 'channels' => $channels];
    }

    /**
     * What needs the owner's decision across the agency's tickets: the ones waiting on them first, then late or stuck ones that
     * have not been asked about today. At most six, each with the action that does it.
     *
     * @return list<array<string, mixed>>
     */
    public function decisions(int $agencyId, ?\Carbon\CarbonImmutable $today = null): array
    {
        $today ??= TicketHealth::today();
        $base = fn () => Ticket::query()->where('tickets.agency_id', $agencyId)->with(['agency', 'workItem.employee'])
            ->withSum(['timeEntries as logged_minutes' => fn ($q) => $q->whereNotNull('minutes')], 'minutes')
            ->withMax('timeEntries as last_time_at', 'created_at')->withMax('comments as last_comment_at', 'created_at');
        $candidates = $base()->whereIn('status', TicketHealth::WAITING)->orderBy('updated_at')->limit(50)->get()
            ->merge(TicketHealth::apply($base(), 'attention', $today)->orderByRaw('due_date IS NULL')->orderBy('due_date')->limit(100)->get())->unique('id');
        $healths = $candidates->mapWithKeys(fn (Ticket $t): array => [$t->id => TicketHealth::of($t, $today)])->all();
        $actions = $this->forMany($candidates, $healths);
        $weight = ['review_ticket' => 0, self::ASK_UPDATE => 1];

        return $candidates->filter(fn (Ticket $t) => ($actions[$t->id]['kind'] ?? 'done') !== 'done')
            ->map(fn (Ticket $t): array => [
                'ticket_id' => $t->id, 'ticket_key' => $t->key, 'ticket_title' => $t->title, 'project_id' => $t->work_item_id, 'project_title' => $t->workItem?->title,
                'due_date' => $t->due_date?->toDateString(), 'next_action' => $actions[$t->id], 'weight' => $weight[$actions[$t->id]['key']] ?? 2,
            ])->sortBy('weight')->values()->take(6)->all();
    }

    /**
     * What the note would say if AI worded it, for the owner to read and change before sending. Costs one AI use, and only
     * when the owner has chosen AI wording and pressed the button; otherwise the plain note.
     *
     * @return array{note: string, ai: bool}
     */
    public function draftNote(Ticket $ticket, User $owner): array
    {
        $health = TicketHealth::of($ticket);
        $ai = ProjectAutomation::for($owner->agency)['ticket_ai_notes'] ? app(\App\Services\Ai\ProjectAlerts::class)->ticketNote($owner, $ticket, self::behind($health)) : null;

        return ['note' => $ai ?? self::plainNote(self::label($ticket), $health), 'ai' => $ai !== null];
    }

    /** The most automatic notes one person gets in one run, however many of their tickets are behind. */
    public const PER_PERSON = 3;

    /**
     * The daily run for agencies that chose "Auto" for tickets: one short note to the employee on each late or stuck ticket
     * that was not asked about in the last day. Never tickets waiting on the owner, never AI wording, at most MAX_PER_RUN
     * notes per agency and PER_PERSON per employee. Every note lands in Recent activity, where it can be undone.
     * Returns how many notes went out.
     */
    public function runAuto(?\Carbon\CarbonImmutable $today = null): int
    {
        $today ??= TicketHealth::today();
        $sent = 0;
        \App\Models\Agency::query()->where('status', 'active')->whereNotNull('project_automation')->orderBy('id')->each(function (\App\Models\Agency $agency) use ($today, &$sent): void {
            if (ProjectAutomation::for($agency)['ticket_ask'] !== 'auto') {
                return;
            }
            $owner = User::query()->with('agency')->where('agency_id', $agency->id)->where('role', \App\Enums\Role::AgencyOwner->value)->where('is_active', true)->orderBy('id')->first();
            if ($owner === null) {
                return;
            }
            $base = fn () => Ticket::query()->where('tickets.agency_id', $agency->id)->whereNotIn('status', TicketHealth::WAITING)->with(['agency', 'workItem.employee'])
                ->withSum(['timeEntries as logged_minutes' => fn ($q) => $q->whereNotNull('minutes')], 'minutes')
                ->withMax('timeEntries as last_time_at', 'created_at')->withMax('comments as last_comment_at', 'created_at');
            $candidates = TicketHealth::apply($base(), 'late', $today)->orderBy('due_date')->limit(100)->get()
                ->merge(TicketHealth::apply($base(), 'stuck', $today)->orderBy('updated_at')->limit(100)->get())->unique('id');
            $count = 0;
            $perPerson = [];
            foreach ($candidates as $ticket) {
                $employee = $ticket->workItem?->employee;
                if ($count >= ProjectAutomation::MAX_PER_RUN) {
                    break;
                }
                if ($employee === null || ! $employee->is_active || ($perPerson[$employee->id] ?? 0) >= self::PER_PERSON) {
                    continue;
                }
                if ($this->askForUpdate($ticket, $owner, null, true)['applied']) {
                    $perPerson[$employee->id] = ($perPerson[$employee->id] ?? 0) + 1;
                    $count++;
                    $sent++;
                }
            }
        });

        return $sent;
    }
}