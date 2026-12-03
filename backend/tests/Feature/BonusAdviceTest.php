<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Services\Performance\BonusAdvice;
use App\Services\Performance\Scorecard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Bonus advice from the written policy: a label with its reasons, a tier amount only if management set one, never AI. */
class BonusAdviceTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.currency' => 'USD', 'performance.bonus.tiers' => [['from' => 90, 'key' => 'high', 'label' => 'High', 'amount_minor' => 50000], ['from' => 80, 'key' => 'standard', 'label' => 'Standard', 'amount_minor' => null]]]);
        $this->employee = User::factory()->create(['role' => Role::Employee]);
    }

    /** @param  array<string, array{score: int|null, confidence: string}>  $byPeriod */
    private function advice(array $byPeriod, string $period = '2026-11')
    {
        $cards = Mockery::mock(Scorecard::class);
        $cards->shouldReceive('compute')->andReturnUsing(fn ($e, string $p) => ['period' => $p, 'parts' => [], 'points' => 0, 'note' => null] + ($byPeriod[$p] ?? ['score' => null, 'confidence' => 'none']));

        return (new BonusAdvice($cards))->advise($this->employee, $period, ['period' => $period, 'parts' => [], 'points' => 0, 'note' => null] + $byPeriod[$period]);
    }

    public function test_every_score_high_with_enough_data_is_eligible_and_the_tier_amount_comes_from_the_policy_only(): void
    {
        $high = $this->advice(['2026-11' => ['score' => 92, 'confidence' => 'high'], '2026-10' => ['score' => 85, 'confidence' => 'medium']]);
        $this->assertSame('eligible', $high['label']);
        $this->assertSame(['high', 50000, 'USD'], [$high['tier'], $high['suggested_amount_minor'], $high['currency']]);
        $this->assertStringContainsString('Scores of the last 2 months: 92, 85.', $high['reasons'][0]);

        $standard = $this->advice(['2026-11' => ['score' => 84, 'confidence' => 'high'], '2026-10' => ['score' => 88, 'confidence' => 'high']]);
        $this->assertSame(['eligible', 'standard', null, null], [$standard['label'], $standard['tier'], $standard['suggested_amount_minor'], $standard['currency']], 'No amount is made up when management set none');
    }

    public function test_a_lower_month_or_thin_data_needs_a_look_and_a_low_score_is_not_eligible(): void
    {
        $this->assertSame('review', $this->advice(['2026-11' => ['score' => 90, 'confidence' => 'high'], '2026-10' => ['score' => 75, 'confidence' => 'high']])['label']);
        $thin = $this->advice(['2026-11' => ['score' => 90, 'confidence' => 'high'], '2026-10' => ['score' => 90, 'confidence' => 'low']]);
        $this->assertSame('review', $thin['label']);
        $this->assertContains('The data behind some months is thin.', $thin['reasons']);
        $this->assertSame('not_eligible', $this->advice(['2026-11' => ['score' => 60, 'confidence' => 'high'], '2026-10' => ['score' => 90, 'confidence' => 'high']])['label']);
    }

    public function test_a_month_without_a_score_is_never_judged_as_failed(): void
    {
        $none = $this->advice(['2026-11' => ['score' => null, 'confidence' => 'none'], '2026-10' => ['score' => 90, 'confidence' => 'high']]);

        $this->assertSame('review', $none['label']);
        $this->assertStringContainsString('not enough data', $none['reasons'][0]);
    }

    public function test_storing_keeps_a_decision_while_the_advice_is_unchanged_and_resets_it_when_it_changes(): void
    {
        $service = new BonusAdvice(Mockery::mock(Scorecard::class));
        $eligible = ['label' => 'eligible', 'reasons' => ['x'], 'tier' => 'standard', 'suggested_amount_minor' => null, 'currency' => null];
        $row = $service->store($this->employee, '2026-11', $eligible);
        $row->update(['decision' => 'approved', 'decided_at' => now()]);

        $this->assertSame('approved', $service->store($this->employee, '2026-11', $eligible)->decision);
        $this->assertSame('pending', $service->store($this->employee, '2026-11', ['label' => 'review'] + $eligible)->decision);
    }
}
