<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\RushRequest;
use App\Models\User;
use App\Services\RushQuoteGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The pricing guide for urgent requests: arithmetic on past quotes of the same kind, a guide only, admins only. */
class RushQuoteGuideTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.currency' => 'USD']);
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
    }

    public function test_with_too_few_past_quotes_it_says_so_instead_of_guessing(): void
    {
        $this->rush('extra_employee', 'accepted', 10, 40000);
        $this->rush('extra_employee', 'quoted', 10, 50000);
        $new = $this->rush('extra_employee', 'pending', 5);

        $guide = app(RushQuoteGuide::class)->for($new);

        $this->assertFalse($guide['enough']);
        $this->assertSame(2, $guide['samples']);
        $this->assertNull($guide['per_hour']);
        $this->assertStringContainsString('Not enough past quotes', $guide['note']);
    }

    public function test_the_guide_is_the_middle_half_of_past_prices_per_hour_in_whole_minor_units(): void
    {
        // Per hour: 30.00, 40.00, 50.00, 60.00, 100.00 (the 100.00 one never moves the middle).
        foreach ([[10, 30000], [5, 20000], [10, 50000], [2, 12000], [1, 10000]] as [$hours, $minor]) {
            $this->rush('priority_insert', 'accepted', $hours, $minor);
        }
        $this->rush('priority_insert', 'expired', 4, 20000);
        // Other kinds and other currencies are never mixed in.
        $this->rush('extra_employee', 'accepted', 1, 900000);
        $this->rush('priority_insert', 'accepted', 1, 900000, 'EUR');
        $new = $this->rush('priority_insert', 'pending', 5);

        $guide = app(RushQuoteGuide::class)->for($new);

        $this->assertTrue($guide['enough']);
        $this->assertSame(6, $guide['samples']);
        // Sorted per hour (minor): 3000, 4000, 5000, 5000, 6000, 10000. p25 = index 1, median = index 2 or 3, p75 = index 4.
        $this->assertSame(['low' => '40.00 USD', 'middle' => '50.00 USD', 'high' => '60.00 USD'], $guide['per_hour']);
        $this->assertSame('200.00 USD', $guide['for_request']['low']);
        $this->assertSame('250.00 USD', $guide['for_request']['middle']);
        $this->assertSame(25000, $guide['for_request']['middle_minor']);
        $this->assertSame(83, $guide['accepted_share'], '5 accepted and 1 expired');
        $this->assertStringContainsString('You set the price.', $guide['note']);
    }

    public function test_only_admins_see_it_and_only_while_a_price_is_still_to_be_set(): void
    {
        foreach (range(1, 3) as $n) {
            $this->rush('priority_insert', 'accepted', 10, 40000);
        }
        $pending = $this->rush('priority_insert', 'pending', 5);
        $done = $this->rush('priority_insert', 'fulfilled', 5, 20000);

        $list = $this->actingAs($this->admin)->getJson('/api/admin/rush-requests')->assertOk()->json('rush_requests');
        $byId = collect($list)->keyBy('id');

        $this->assertTrue($byId[$pending->id]['quote_guide']['enough']);
        $this->assertNull($byId[$done->id]['quote_guide']);
        $this->actingAs($this->owner)->getJson('/api/agency/rush-requests')->assertOk();
        $this->assertStringNotContainsString('quote_guide', $this->actingAs($this->owner)->getJson('/api/agency/rush-requests')->getContent());
        $this->actingAs($this->owner)->getJson('/api/admin/rush-requests')->assertForbidden();
    }

    private function rush(string $type, string $status, float $hours, ?int $quoted = null, string $currency = 'USD'): RushRequest
    {
        return RushRequest::forceCreate([
            'agency_id' => $this->agency->id, 'requested_by' => $this->owner->id, 'type' => $type, 'title' => 'Urgent', 'description' => 'x', 'estimated_hours' => $hours,
            'needed_by' => now()->addDays(2)->toDateString(), 'reason' => 'x', 'status' => $status, 'quoted_amount_minor' => $quoted, 'currency' => $currency,
        ]);
    }
}
