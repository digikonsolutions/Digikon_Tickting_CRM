<?php

namespace App\Services\Performance;

use App\Models\AttendanceRecord;
use App\Models\BonusRecommendation;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Bonus advice from the written policy in config/performance.php, never from AI. The label (eligible, needs a look, not
 * eligible) comes with the reasons it used, and a suggested amount only from the policy's fixed tiers (none until management
 * sets one). It is advice: an administrator approves or declines it, and nothing here creates a payment.
 */
class BonusAdvice
{
    private const LEVEL = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];

    public function __construct(private Scorecard $scorecards) {}

    /**
     * @param  array{score: int|null, confidence: string}  $card  this month's scorecard
     * @return array{label: string, reasons: list<string>, tier: string|null, suggested_amount_minor: int|null, currency: string|null}
     */
    public function advise(User $employee, string $period, array $card): array
    {
        $policy = config('performance.bonus');
        $months = max(1, (int) $policy['months']);
        $reasons = [];
        $window = [$card];
        for ($i = 1; $i < $months; $i++) {
            $window[] = $this->scorecards->compute($employee, CarbonImmutable::createFromFormat('!Y-m', $period)->subMonths($i)->format('Y-m'));
        }
        $late = $this->lateShare($employee, $period, $months);

        $scores = array_column($window, 'score');
        if (in_array(null, $scores, true)) {
            return $this->result('review', ['There is not enough data in every one of the last '.$months.' months to judge.'], null);
        }
        $lowest = min($scores);
        $need = self::LEVEL[$policy['min_confidence']] ?? 2;
        $confident = collect($window)->every(fn (array $c): bool => (self::LEVEL[$c['confidence']] ?? 0) >= $need);

        $reasons[] = 'Scores of the last '.$months.' month'.($months === 1 ? '' : 's').': '.implode(', ', $scores).'.';
        $reasons[] = $late === null ? 'No attendance days to judge lateness.' : sprintf('%d%% of attended days were late.', round($late * 100));
        if ($lowest >= $policy['min_score'] && $confident && ($late === null || $late <= $policy['max_late_share'])) {
            $tier = collect($policy['tiers'])->sortByDesc('from')->first(fn (array $t): bool => $card['score'] >= $t['from']);

            return $this->result('eligible', [...$reasons, "Every score is at least {$policy['min_score']} with enough data."], $tier);
        }
        if ($lowest >= $policy['review_from']) {
            if (! $confident) {
                $reasons[] = 'The data behind some months is thin.';
            }
            if ($lowest < $policy['min_score']) {
                $reasons[] = "The lowest score is below {$policy['min_score']}.";
            }
            if ($late !== null && $late > $policy['max_late_share']) {
                $reasons[] = 'Lateness is above what the policy allows.';
            }

            return $this->result('review', $reasons, null);
        }

        return $this->result('not_eligible', [...$reasons, "The lowest score is below {$policy['review_from']}."], null);
    }

    /** Saves the advice for the month, keeping a decision already made while the policy is unchanged. */
    public function store(User $employee, string $period, array $advice): BonusRecommendation
    {
        $row = BonusRecommendation::query()->firstOrNew(['user_id' => $employee->id, 'period' => $period]);
        $same = $row->exists && $row->policy_version === config('performance.bonus.policy_version') && $row->label === $advice['label'];
        $row->fill([
            'policy_version' => config('performance.bonus.policy_version'), 'label' => $advice['label'], 'reasons' => $advice['reasons'], 'tier' => $advice['tier'],
            'suggested_amount_minor' => $advice['suggested_amount_minor'], 'currency' => $advice['currency'],
        ]);
        if ($row->exists && ! $same) {
            // The advice changed, so an earlier decision no longer stands.
            $row->fill(['decision' => 'pending', 'decided_by' => null, 'decided_at' => null, 'note' => null]);
        }
        $row->save();

        return $row->refresh();
    }

    /** @param  array{key: string, label: string, amount_minor: int|null}|null  $tier */
    private function result(string $label, array $reasons, ?array $tier): array
    {
        return [
            'label' => $label, 'reasons' => $reasons, 'tier' => $tier['key'] ?? null,
            'suggested_amount_minor' => $tier['amount_minor'] ?? null, 'currency' => ($tier['amount_minor'] ?? null) === null ? null : (string) config('billing.currency'),
        ];
    }

    /** The share of attended days that were late over the window, or null with no attended days. */
    private function lateShare(User $employee, string $period, int $months): ?float
    {
        $end = CarbonImmutable::createFromFormat('!Y-m', $period)->endOfMonth();
        $records = AttendanceRecord::query()->where('user_id', $employee->id)->whereBetween('work_date', [$end->subMonths($months - 1)->startOfMonth()->toDateString(), $end->toDateString()])
            ->whereIn('status', ['present', 'late', 'half_day', 'incomplete'])->get(['is_late']);

        return $records->isEmpty() ? null : $records->where('is_late', true)->count() / $records->count();
    }
}
