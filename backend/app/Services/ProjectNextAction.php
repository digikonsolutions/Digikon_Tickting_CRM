<?php

namespace App\Services;

use App\Models\ProjectAction;
use App\Models\User;
use App\Models\WorkItem;
use App\Notifications\WorkReminder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one thing an agency owner should do about a project, chosen by rules (no AI) from its schedule and its tickets:
 *  1. tickets waiting on the owner's review or answer  -> open them (the owner is the bottleneck);
 *  2. past due, or booked past the due date            -> ask the assignee for an update (one click, once a day);
 *  3. due soon with nothing booked                     -> review the plan;
 *  4. delivered in the last 30 days, no report shared  -> send the delivery report.
 * A project with nothing to do gets null. `kind` is "apply" (a button that does something), "link" (opens a screen)
 * or "done" (already done today, shown as a note).
 */
class ProjectNextAction
{
    public const ASK_UPDATE = 'ask_update';

    public const COOLDOWN_HOURS = 24;

    public const REPORT_DAYS = 30;

    /**
     * Next actions for a page of projects, with three grouped queries however many projects there are.
     *
     * @param  Collection<int, WorkItem>|iterable<WorkItem>  $items
     * @param  array<int, array{state: string|null, reason: string|null, days: int|null}>  $health  by project id
     * @return array<int, array<string, mixed>|null> by project id
     */
    public function forMany(iterable $items, array $health, ?CarbonImmutable $today = null): array
    {
        $items = collect($items);
        $ids = $items->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $today ??= ProjectHealth::today();
        $waiting = DB::table('tickets')->whereIn('work_item_id', $ids)->whereIn('status', ['in_review', 'waiting_on_client'])
            ->selectRaw('work_item_id, COUNT(*) AS n')->groupBy('work_item_id')->pluck('n', 'work_item_id');
        $asked = ProjectAction::query()->whereIn('work_item_id', $ids)->where('type', self::ASK_UPDATE)->whereNull('undone_at')
            ->where('created_at', '>=', now()->subHours(self::COOLDOWN_HOURS))
            ->selectRaw('work_item_id, MAX(created_at) AS at')->groupBy('work_item_id')->pluck('at', 'work_item_id');
        $shared = DB::table('client_report_shares')->whereIn('work_item_id', $ids)->distinct()->pluck('work_item_id')->flip();

        $mode = ProjectAutomation::for(\App\Models\Agency::query()->find($items->first()->agency_id))['ask_update'];
        $out = [];
        foreach ($items as $item) {
            $out[$item->id] = $this->choose($item, $health[$item->id] ?? ProjectHealth::of($item, $today), (int) ($waiting[$item->id] ?? 0), $asked[$item->id] ?? null, isset($shared[$item->id]), $today, $mode);
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function choose(WorkItem $item, array $health, int $waiting, mixed $askedAt, bool $reportShared, CarbonImmutable $today, string $askMode = 'ask'): ?array
    {
        if (in_array($item->status, ProjectHealth::OPEN, true)) {
            if ($waiting > 0) {
                return [
                    'key' => 'review_tickets', 'kind' => 'link', 'label' => 'Review '.$waiting.' '.($waiting === 1 ? 'ticket' : 'tickets'),
                    'detail' => 'Waiting on you, so the work cannot move on', 'to' => '/agency/tickets?project='.$item->id.'&waiting=you',
                ];
            }
            $late = in_array($health['reason'] ?? null, ['past_due', 'booked_past_due'], true);
            if ($late && $askMode !== 'off' && $item->employee_id !== null && $item->employee?->is_active) {
                $first = explode(' ', trim((string) $item->employee->name))[0];
                if ($askedAt !== null) {
                    return ['key' => self::ASK_UPDATE, 'kind' => 'done', 'label' => 'Asked '.$first.' for an update', 'detail' => CarbonImmutable::parse($askedAt)->diffForHumans(), 'at' => CarbonImmutable::parse($askedAt)->toISOString()];
                }

                return ['key' => self::ASK_UPDATE, 'kind' => 'apply', 'label' => 'Ask '.$first.' for an update', 'detail' => 'Review the note, then send it to '.$first, 'action' => self::ASK_UPDATE, 'note' => self::plainNote(self::behind($health)), 'to_name' => $first];
            }
            if (($health['reason'] ?? null) === 'not_booked') {
                return ['key' => 'review_plan', 'kind' => 'link', 'label' => 'Review the plan', 'detail' => 'Due soon and no work is booked', 'to' => '/agency/projects/'.$item->id];
            }

            return null;
        }
        if ($item->status === 'completed' && ! $reportShared && $item->completed_at !== null && $item->completed_at->greaterThanOrEqualTo($today->subDays(self::REPORT_DAYS))) {
            return ['key' => 'send_report', 'kind' => 'link', 'label' => 'Send the delivery report', 'detail' => 'Delivered '.$item->completed_at->diffForHumans(), 'to' => '/agency/projects/'.$item->id.'/report'];
        }

        return null;
    }

    /** How far behind, as a phrase: "2 days past its due date". */
    public static function behind(array $health): string
    {
        $days = (int) $health['days'].' '.((int) $health['days'] === 1 ? 'day' : 'days');

        return match ($health['reason'] ?? null) {
            'past_due' => $days.' past its due date',
            'booked_past_due' => 'booked '.$days.' past the due date',
            default => 'behind schedule',
        };
    }

    /** The note sent when the owner does not write their own. */
    public static function plainNote(string $behind): string
    {
        return 'It is '.$behind.'. Please add a note on the project, or tell your manager what is needed to finish it.';
    }

    /**
     * What the note would say if AI worded it, for the owner to read and change before sending. Costs one AI use, and only
     * when the owner has chosen AI wording and pressed the button; otherwise the plain note.
     *
     * @return array{note: string, ai: bool}
     */
    public function draftNote(WorkItem $item, User $owner): array
    {
        $behind = self::behind(ProjectHealth::of($item));
        $ai = ProjectAutomation::for($owner->agency)['ai_notes'] ? app(\App\Services\Ai\ProjectAlerts::class)->note($owner, $item, $behind) : null;

        return ['note' => $ai ?? self::plainNote($behind), 'ai' => $ai !== null];
    }

    /**
     * Apply the "ask for an update" action: a short in-app note (and email, if they allow it) to the assigned employee,
     * written by rule from counts and dates, never from client details. At most once a day per project.
     *
     * @return array{applied: bool, at: string}
     */
    public function askForUpdate(WorkItem $item, User $owner, bool $auto = false, ?string $custom = null): array
    {
        $recent = ProjectAction::query()->where('work_item_id', $item->id)->where('type', self::ASK_UPDATE)->whereNull('undone_at')
            ->where('created_at', '>=', now()->subHours(self::COOLDOWN_HOURS))->latest('created_at')->first();
        if ($recent !== null) {
            return ['applied' => false, 'at' => $recent->created_at->toISOString()];
        }
        $employee = $item->employee;
        abort_unless($employee !== null && $employee->is_active, 422, 'This project has no active employee to ask.');

        $health = ProjectHealth::of($item);
        $behind = self::behind($health);
        // What the owner saw and may have changed is sent exactly as written. Otherwise the plain sentence, or AI's if chosen
        // (never in the automatic run: it must not spend credit).
        $body = $custom !== null && trim($custom) !== '' ? trim($custom) : null;
        $written = $body !== null;
        if ($body === null && ! $auto && ProjectAutomation::for($owner->agency)['ai_notes']) {
            $body = app(\App\Services\Ai\ProjectAlerts::class)->note($owner, $item, $behind);
        }
        $ai = $body !== null && ! $written;
        $body ??= self::plainNote($behind);
        $channels = app(NotificationPreferences::class)->channelsFor($employee, 'reminder');
        $action = ProjectAction::create(['agency_id' => $item->agency_id, 'work_item_id' => $item->id, 'user_id' => $auto ? null : $owner->id, 'type' => self::ASK_UPDATE,
            'payload' => ['to' => $employee->id, 'reason' => $health['reason'], 'auto' => $auto, 'ai' => $ai, 'custom' => $written, 'note' => $body, 'channels' => $channels]]);
        $employee->notifyNow(new WorkReminder([
            'kind' => 'owner_update_request', 'dedupe_key' => 'ask_update:'.$action->id,
            'title' => 'An update is requested on "'.$item->title.'"',
            'body' => $body,
            'project_id' => $item->id, 'url_path' => '/my-work', 'actor_name' => $owner->agency?->name,
        ]));

        return ['applied' => true, 'at' => $action->created_at->toISOString(), 'to' => $employee->name, 'note' => $body, 'channels' => $channels];
    }

    /**
     * The daily run for agencies that chose "Auto": asks for an update on each late project that has not been asked in the
     * last day, at most MAX_PER_RUN per agency. Returns how many notes went out.
     */
    public function runAuto(?CarbonImmutable $today = null): int
    {
        $today ??= ProjectHealth::today();
        $sent = 0;
        \App\Models\Agency::query()->where('status', 'active')->whereNotNull('project_automation')->orderBy('id')->each(function (\App\Models\Agency $agency) use ($today, &$sent): void {
            if (ProjectAutomation::for($agency)['ask_update'] !== 'auto') {
                return;
            }
            $owner = User::query()->with('agency')->where('agency_id', $agency->id)->where('role', \App\Enums\Role::AgencyOwner->value)->where('is_active', true)->orderBy('id')->first();
            if ($owner === null) {
                return;
            }
            $late = ProjectHealth::apply(WorkItem::query()->where('agency_id', $agency->id)->whereNotNull('employee_id')->with('employee'), 'late', $today)->orderBy('due_date')->limit(100)->get();
            $atRisk = ProjectHealth::apply(WorkItem::query()->where('agency_id', $agency->id)->whereNotNull('employee_id')->with('employee'), 'at_risk', $today)->orderBy('due_date')->limit(100)->get();
            $count = 0;
            foreach ($late->merge($atRisk)->unique('id') as $item) {
                if ($count >= ProjectAutomation::MAX_PER_RUN) {
                    break;
                }
                $health = ProjectHealth::of($item, $today);
                if (! in_array($health['reason'], ['past_due', 'booked_past_due'], true) || ! $item->employee?->is_active) {
                    continue;
                }
                if ($this->askForUpdate($item, $owner, true)['applied']) {
                    $count++;
                    $sent++;
                }
            }
        });

        return $sent;
    }
    /** How long after applying an action it can still be taken back. */
    public const UNDO_MINUTES = 15;

    /**
     * Take back an "ask for an update": the note is removed from the employee's inbox if they have not read it yet.
     * Once read (or after UNDO_MINUTES) it cannot be unsent.
     */
    public function undo(ProjectAction $action): void
    {
        abort_unless(in_array($action->type, [self::ASK_UPDATE, TicketNextAction::ASK_UPDATE], true) && $action->undone_at === null, 422, 'This action cannot be undone.');
        abort_unless($action->created_at->greaterThan(now()->subMinutes(self::UNDO_MINUTES)), 422, 'It is too late to undo this.');
        $notice = \Illuminate\Notifications\DatabaseNotification::query()
            ->where('notifiable_id', $action->payload['to'] ?? 0)->where('data->dedupe_key', 'ask_update:'.$action->id)->first();
        abort_if($notice !== null && $notice->read_at !== null, 422, 'The employee has already read it.');
        $notice?->delete();
        $action->forceFill(['undone_at' => now()])->save();
    }

    /**
     * What the owner has to decide (the next actions that need a person) and what was done lately, newest first.
     *
     * @return array{decisions: list<array<string, mixed>>, activity: list<array<string, mixed>>}
     */
    public function feed(int $agencyId, ?CarbonImmutable $today = null, string $scope = 'projects'): array
    {
        $today ??= ProjectHealth::today();
        if ($scope === 'tickets') {
            return ['decisions' => app(TicketNextAction::class)->decisions($agencyId), 'activity' => $this->activity($agencyId)];
        }
        $open = WorkItem::query()->where('agency_id', $agencyId)->whereIn('status', ProjectHealth::OPEN)->with('employee')->orderBy('due_date')->limit(100)->get();
        $actions = $this->forMany($open, [], $today);
        $auto = ProjectAutomation::for(\App\Models\Agency::query()->find($agencyId))['ask_update'] === 'auto';
        $decisions = $open->filter(fn (WorkItem $item) => ($actions[$item->id]['kind'] ?? null) !== null && $actions[$item->id]['kind'] !== 'done' && ! ($auto && $actions[$item->id]['key'] === self::ASK_UPDATE))
            ->map(fn (WorkItem $item): array => ['project_id' => $item->id, 'project_title' => $item->title, 'due_date' => $item->due_date?->toDateString(), 'next_action' => $actions[$item->id], 'weight' => $actions[$item->id]['key'] === 'review_tickets' ? 0 : ($actions[$item->id]['key'] === self::ASK_UPDATE ? 1 : 2)])
            ->sortBy('weight')->values()->take(6)->all();

        return ['decisions' => $decisions, 'activity' => $this->activity($agencyId)];
    }

    /** The latest applied actions of the agency, projects and tickets together, newest first. */
    private function activity(int $agencyId): array
    {
        $recent = ProjectAction::query()->where('agency_id', $agencyId)->with(['workItem:id,title', 'user:id,name'])->latest('created_at')->latest('id')->limit(10)->get();
        $names = User::query()->whereIn('id', $recent->map(fn (ProjectAction $a) => $a->payload['to'] ?? 0)->all())->pluck('name', 'id');
        $activity = $recent
            ->map(fn (ProjectAction $a): array => [
                'id' => $a->id, 'type' => $a->type, 'project_id' => $a->work_item_id, 'project_title' => $a->workItem?->title,
                'by' => $a->user?->name, 'auto' => (bool) ($a->payload['auto'] ?? false), 'at' => $a->created_at->toISOString(), 'undone' => $a->undone_at !== null,
                'can_undo' => $a->undone_at === null && in_array($a->type, [self::ASK_UPDATE, TicketNextAction::ASK_UPDATE], true) && $a->created_at->greaterThan(now()->subMinutes(self::UNDO_MINUTES)),
                'text' => 'Asked '.($names[$a->payload['to'] ?? 0] ?? 'the employee').' for an update'.($a->type === TicketNextAction::ASK_UPDATE ? ' on '.($a->payload['ticket_key'] ?? 'a ticket') : ''),
                'to_name' => $names[$a->payload['to'] ?? 0] ?? null, 'note' => $a->payload['note'] ?? null, 'channels' => $a->payload['channels'] ?? [],
            ])->all();

        return $activity;
    }
}