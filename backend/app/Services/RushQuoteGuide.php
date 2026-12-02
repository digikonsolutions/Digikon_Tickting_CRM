<?php

namespace App\Services;

use App\Models\RushRequest;

/**
 * A guide for pricing an urgent request, from the quotes already sent for the same kind of request: the price per hour that
 * quotes usually had, and what that comes to for this request. Plain arithmetic, no AI; money stays in whole minor units.
 * It is only a guide: the administrator sets the price, and with too few past quotes it says so instead of guessing.
 */
class RushQuoteGuide
{
    /** The fewest past quotes a guide is given from. */
    private const MIN_SAMPLES = 3;

    /**
     * @return array{samples: int, enough: bool, currency: string, per_hour: array{low: string, middle: string, high: string}|null, for_request: array{low: string, middle: string, high: string, middle_minor: int}|null, accepted_share: int|null, note: string}
     */
    public function for(RushRequest $request): array
    {
        $currency = (string) ($request->currency ?: config('billing.currency'));
        $quotes = RushRequest::query()->where('type', $request->type)->where('currency', $currency)->whereKeyNot($request->id)
            ->whereNotNull('quoted_amount_minor')->where('estimated_hours', '>', 0)->get(['status', 'quoted_amount_minor', 'estimated_hours']);
        $answered = $quotes->filter(fn (RushRequest $q): bool => in_array($q->status, ['accepted', 'fulfilled'], true))->count();
        $lapsed = $quotes->where('status', 'expired')->count();
        $share = $answered + $lapsed > 0 ? (int) round($answered / ($answered + $lapsed) * 100) : null;

        // Rates per hour, in minor units, lowest first.
        $rates = $quotes->map(fn (RushRequest $q): int => (int) round($q->quoted_amount_minor / (float) $q->estimated_hours))->sort()->values();
        if ($rates->count() < self::MIN_SAMPLES) {
            return ['samples' => $rates->count(), 'enough' => false, 'currency' => $currency, 'per_hour' => null, 'for_request' => null, 'accepted_share' => $share,
                'note' => 'Not enough past quotes of this kind yet for a guide (at least '.self::MIN_SAMPLES.' are needed).'];
        }
        $at = fn (float $p): int => (int) $rates[(int) round(($rates->count() - 1) * $p)];
        [$low, $middle, $high] = [$at(0.25), $at(0.5), $at(0.75)];
        $hours = (float) $request->estimated_hours;
        $times = fn (int $rate): int => (int) round($rate * $hours);

        return [
            'samples' => $rates->count(), 'enough' => true, 'currency' => $currency,
            'per_hour' => ['low' => RushPresenter::money($low, $currency), 'middle' => RushPresenter::money($middle, $currency), 'high' => RushPresenter::money($high, $currency)],
            'for_request' => [
                'low' => RushPresenter::money($times($low), $currency), 'middle' => RushPresenter::money($times($middle), $currency), 'high' => RushPresenter::money($times($high), $currency),
                'middle_minor' => $times($middle),
            ],
            'accepted_share' => $share,
            'note' => 'A guide from '.$rates->count().' past quotes of this kind (the middle half of their price per hour). You set the price.',
        ];
    }
}
