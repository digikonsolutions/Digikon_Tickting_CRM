<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\AgencyRequest;
use App\Models\Ticket;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One plain list of the agencies that need a look, each with the reasons. Signals are counted from the database by plain
 * rules, with no AI and no score that hides how it was made: an agency is "needs attention" when any reason is serious,
 * "watch" when any is mild. For administrators only. Counts and dates; no private text.
 */
class AgencyHealth
{
    /** @return list<array{id: int, name: string, level: string, signals: list<array{key: string, severity: string, text: string}>}> */
    public function all(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(config('app.timezone'));
        $today = $now->startOfDay();
        $agencies = Agency::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        if ($agencies->isEmpty()) {
            return [];
        }
        $ids = $agencies->pluck('id');

        $overdue = WorkItem::query()->whereIn('agency_id', $ids)->whereIn('status', ['scheduled', 'in_progress'])->whereDate('due_date', '<', $today->toDateString())
            ->selectRaw('agency_id, COUNT(*) AS n')->groupBy('agency_id')->pluck('n', 'agency_id');
        $critical = Ticket::query()->whereIn('agency_id', $ids)->whereNotNull('type')->where('priority', 'urgent')->whereNotIn('status', ['resolved', 'closed', 'rejected', 'cancelled'])
            ->selectRaw('agency_id, COUNT(*) AS n')->groupBy('agency_id')->pluck('n', 'agency_id');
        $stalled = Ticket::query()->whereIn('agency_id', $ids)->whereNotNull('type')->where('status', 'waiting_agency')
            ->where('waiting_since', '<=', $now->subDays((int) config('support.waiting_agency_stalled_business_days', 5) + 2))
            ->selectRaw('agency_id, COUNT(*) AS n')->groupBy('agency_id')->pluck('n', 'agency_id');
        $unanswered = AgencyRequest::query()->whereIn('agency_id', $ids)->where('status', 'open')->where('created_at', '<=', $now->subDays(2))
            ->selectRaw('agency_id, COUNT(*) AS n')->groupBy('agency_id')->pluck('n', 'agency_id');
        $contracts = app(AgencyContracts::class)->summaries($ids->all());
        // Open projects with no ticket made or changed for two weeks: work that has gone quiet.
        $quiet = DB::table('work_items as w')->whereIn('w.agency_id', $ids)->whereIn('w.status', ['scheduled', 'in_progress'])->where('w.awaiting_schedule', false)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tickets as t')->whereColumn('t.work_item_id', 'w.id')->where('t.updated_at', '>=', $now->subDays(14)))
            ->selectRaw('w.agency_id, COUNT(*) AS n')->groupBy('w.agency_id')->pluck('n', 'agency_id');

        $rows = [];
        foreach ($agencies as $agency) {
            $signals = [];
            $add = function (string $key, string $severity, string $text) use (&$signals): void {
                $signals[] = ['key' => $key, 'severity' => $severity, 'text' => $text];
            };
            $contract = $contracts[$agency->id] ?? null;
            $days = AgencyContracts::daysRemaining($contract, $today);
            if ($days !== null && $days >= 0 && $days <= 30) {
                $add('contract_ending', $days <= 7 ? 'serious' : 'mild', $days === 0 ? 'The contract ends today.' : "The contract ends in {$days} ".($days === 1 ? 'day' : 'days').'.');
            }
            $included = AgencyContracts::limits($contract)['hours'];
            if ($included !== null && $included > 0) {
                $booked = (float) app(AgencyInsights::class)->usage($agency->id)['month_hours'];
                if ($booked >= $included) {
                    $add('hours_used', 'serious', 'All '.$this->h($included).' of this month\'s plan hours are booked.');
                } elseif ($booked >= $included * 0.9) {
                    $add('hours_used', 'mild', $this->h($booked).' of '.$this->h($included).' plan hours are booked this month.');
                }
            }
            if (($overdue[$agency->id] ?? 0) >= 3) {
                $add('overdue', 'serious', $overdue[$agency->id].' projects are overdue.');
            } elseif (($overdue[$agency->id] ?? 0) > 0) {
                $add('overdue', 'mild', $overdue[$agency->id].' '.($overdue[$agency->id] === 1 ? 'project is' : 'projects are').' overdue.');
            }
            if (($critical[$agency->id] ?? 0) > 0) {
                $add('critical', 'serious', $critical[$agency->id].' critical support '.($critical[$agency->id] === 1 ? 'ticket is' : 'tickets are').' open.');
            }
            if (($unanswered[$agency->id] ?? 0) > 0) {
                $add('requests', 'mild', $unanswered[$agency->id].' '.($unanswered[$agency->id] === 1 ? 'request has' : 'requests have').' waited more than two days.');
            }
            if (($stalled[$agency->id] ?? 0) > 0) {
                $add('stalled', 'mild', $stalled[$agency->id].' support '.($stalled[$agency->id] === 1 ? 'ticket has' : 'tickets have').' waited a long time for the agency to answer.');
            }
            if (($quiet[$agency->id] ?? 0) > 0) {
                $add('quiet', 'mild', $quiet[$agency->id].' open '.($quiet[$agency->id] === 1 ? 'project has' : 'projects have').' had no ticket activity for two weeks.');
            }
            if ($signals === []) {
                continue;
            }
            $serious = collect($signals)->contains('severity', 'serious');
            $rows[] = ['id' => $agency->id, 'name' => $agency->name, 'level' => $serious ? 'attention' : 'watch', 'signals' => $signals];
        }
        // Serious first, then the most reasons.
        usort($rows, fn (array $a, array $b): int => [$a['level'] === 'attention' ? 0 : 1, -count($a['signals']), $a['name']] <=> [$b['level'] === 'attention' ? 0 : 1, -count($b['signals']), $b['name']]);

        return $rows;
    }

    private function h(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.').' h';
    }
}
