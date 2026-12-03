<?php

namespace App\Services;

use App\Models\BrowserHistoryEvent;
use App\Models\EmployeeActivityLog;
use App\Models\EmployeeAssignment;
use App\Models\MonitoringConsent;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What an agency owner may see of the monitoring records, in one place so no screen can widen it:
 *
 * - only employees the agency holds right now;
 * - only from the start of that assignment;
 * - browser history and snapshots only from the moment the employee accepted a notice that names the agency owner as a
 *   viewer (config monitoring.agency_sharing_since): nothing recorded under an "administrators only" notice is shown;
 * - never anything linked to another agency's project or ticket;
 * - never browser history or snapshots from a moment the employee's timer ran on an internal team task.
 */
class AgencyMonitoring
{
    /**
     * @return Collection<int, array{user: User, since: CarbonImmutable, shared_since: CarbonImmutable|null}> keyed by employee id
     */
    public function people(int $agencyId, ?int $employeeId = null): Collection
    {
        $assignments = EmployeeAssignment::query()->where('agency_id', $agencyId)->where('status', 'active')
            ->when($employeeId, fn ($query, int $id) => $query->where('employee_id', $id))
            ->with('employee')->orderBy('started_at')->get()->filter(fn (EmployeeAssignment $a): bool => $a->employee !== null);
        $consented = $this->sharingAcceptedAt($assignments->pluck('employee_id')->all());

        return $assignments->mapWithKeys(function (EmployeeAssignment $a) use ($consented): array {
            $since = CarbonImmutable::instance($a->started_at);
            $accepted = $consented[$a->employee_id] ?? null;

            return [$a->employee_id => [
                'user' => $a->employee,
                'since' => $since,
                'shared_since' => $accepted === null ? null : ($accepted->greaterThan($since) ? $accepted : $since),
            ]];
        });
    }

    /**
     * When each employee first accepted a notice that shares browser history and snapshots with their agency.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, CarbonImmutable>
     */
    private function sharingAcceptedAt(array $employeeIds): array
    {
        $from = (string) config('monitoring.agency_sharing_since');
        $first = [];
        foreach (MonitoringConsent::query()->whereIn('user_id', $employeeIds)->orderBy('accepted_at')->get() as $consent) {
            if ($from !== '' && version_compare((string) $consent->policy_version, $from, '>=')) {
                $first[$consent->user_id] ??= CarbonImmutable::instance($consent->accepted_at);
            }
        }

        return $first;
    }

    /** @return Builder<BrowserHistoryEvent> */
    public function browsing(int $agencyId, Collection $people): Builder
    {
        return $this->notTeamTime($this->agencyWork($this->within(BrowserHistoryEvent::query(), 'user_id', 'occurred_at', $people, 'shared_since'), $agencyId), 'browser_history_events', 'occurred_at');
    }

    /** @return Builder<WorkSnapshot> */
    public function snapshots(int $agencyId, Collection $people): Builder
    {
        return $this->notTeamTime($this->agencyWork($this->within(WorkSnapshot::query(), 'user_id', 'captured_at', $people, 'shared_since'), $agencyId), 'work_snapshots', 'captured_at');
    }

    /** Sign-ins, work sessions and ticket activity: shared since the assignment began, as before. @return Builder<EmployeeActivityLog> */
    public function activity(int $agencyId, Collection $people): Builder
    {
        return $this->agencyWork($this->within(EmployeeActivityLog::query(), 'employee_id', 'occurred_at', $people, 'since'), $agencyId);
    }

    /** One person's records each from their own starting moment; with nobody to show, nothing matches. */
    private function within(Builder $query, string $who, string $when, Collection $people, string $from): Builder
    {
        $allowed = $people->filter(fn (array $p): bool => $p[$from] !== null);

        return $query->where(function (Builder $any) use ($allowed, $who, $when, $from): void {
            $any->whereRaw('1 = 0');
            foreach ($allowed as $id => $person) {
                $any->orWhere(fn (Builder $one) => $one->where($who, $id)->where($when, '>=', $person[$from]->utc()->format('Y-m-d H:i:s')));
            }
        });
    }

    /** Nothing recorded while the person's timer ran on an internal team task. */
    private function notTeamTime(Builder $query, string $table, string $when): Builder
    {
        return $query->whereNotExists(fn ($sub) => $sub->from('time_entries as team_time')
            ->whereColumn('team_time.user_id', "{$table}.user_id")
            ->whereNotNull('team_time.team_task_id')->whereNull('team_time.deleted_at')
            ->whereColumn('team_time.started_at', '<=', "{$table}.{$when}")
            ->where(fn ($q) => $q->whereNull('team_time.ended_at')->orWhereColumn('team_time.ended_at', '>=', "{$table}.{$when}")));
    }

    private function agencyWork(Builder $query, int $agencyId): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->whereNull('work_item_id')->orWhereIn('work_item_id', WorkItem::query()->where('agency_id', $agencyId)->select('id')))
            ->where(fn (Builder $q) => $q->whereNull('ticket_id')->orWhereIn('ticket_id', Ticket::query()->where(fn ($t) => $t->where('agency_id', $agencyId)->orWhereIn('work_item_id', WorkItem::query()->where('agency_id', $agencyId)->select('id')))->select('id')));
    }
}
