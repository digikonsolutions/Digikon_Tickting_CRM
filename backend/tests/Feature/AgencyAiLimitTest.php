<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\User;
use App\Services\Ai\AiBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An agency's plan can include its own number of AI uses a day; empty means the general limit. Admins only. */
class AgencyAiLimitTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.agency_daily_limit' => 50, 'ai.daily_call_limit' => 500, 'ai.owner_reserve' => 10]);
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
    }

    public function test_the_limit_is_the_general_one_until_an_administrator_sets_the_agencys_own(): void
    {
        $budget = app(AiBudget::class);
        $this->assertSame(50, $budget->agencyLimit($this->agency->id));

        $this->actingAs($this->admin)->patchJson("/api/admin/agencies/{$this->agency->id}/ai-limit", ['limit' => 120])->assertOk()
            ->assertJsonPath('agency.ai_daily_limit', 120)->assertJsonPath('agency.general_limit', 50);
        $this->assertSame(120, $budget->agencyLimit($this->agency->id));
        $this->assertSame(120, $budget->allowance($this->agency->id)['limit']);

        $this->actingAs($this->admin)->patchJson("/api/admin/agencies/{$this->agency->id}/ai-limit", ['limit' => null])->assertOk()->assertJsonPath('agency.ai_daily_limit', null);
        $this->assertSame(50, $budget->agencyLimit($this->agency->id));
    }

    public function test_a_smaller_limit_is_enforced_for_that_agency_only(): void
    {
        $this->agency->forceFill(['ai_daily_limit' => 2])->save();
        $other = Agency::create(['name' => 'Contoso']);
        $budget = app(AiBudget::class);
        $attrs = fn (Agency $a, string $hash) => ['agency_id' => $a->id, 'user_id' => $this->owner->id, 'purpose' => 'chat_talk', 'driver' => 'fake', 'model' => 'x', 'input_hash' => $hash];

        $this->assertInstanceOf(AiUsage::class, $budget->reserve($attrs($this->agency, 'a'), 0.0));
        $this->assertInstanceOf(AiUsage::class, $budget->reserve($attrs($this->agency, 'b'), 0.0));
        $this->assertSame(AiBudget::DAY_FULL, $budget->reserve($attrs($this->agency, 'c'), 0.0));
        $this->assertInstanceOf(AiUsage::class, $budget->reserve($attrs($other, 'd'), 0.0));
        $this->assertSame(0, $budget->allowance($this->agency->id)['left']);
    }

    public function test_only_administrators_may_set_it_and_it_is_validated(): void
    {
        $url = "/api/admin/agencies/{$this->agency->id}/ai-limit";

        $this->patchJson($url, ['limit' => 5])->assertUnauthorized();
        $this->actingAs($this->owner)->patchJson($url, ['limit' => 5000])->assertForbidden();
        $this->actingAs($this->admin)->patchJson($url, ['limit' => 5000])->assertUnprocessable();
        $this->actingAs($this->admin)->patchJson($url, ['limit' => -1])->assertUnprocessable();
        $this->actingAs($this->admin)->patchJson($url, [])->assertUnprocessable();
        $this->assertNull($this->agency->fresh()->ai_daily_limit);
    }
}
