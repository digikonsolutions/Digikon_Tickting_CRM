<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\User;
use App\Services\Ai\AiAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The owner's own switch for the AI helpers: it can turn them off and on again, and never turn on what is not offered. */
class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.chat.enabled' => true]);
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]);
    }

    public function test_the_helpers_are_on_by_default_and_the_owner_is_told_what_is_sent(): void
    {
        $response = $this->actingAs($this->owner)->getJson('/api/agency/ai-settings')->assertOk()
            ->assertJsonPath('available', true)->assertJsonPath('enabled', true);

        $this->assertSame(['Ticket drafts', "Today's brief", 'Report summaries', 'Client report summaries', 'Project report summaries', 'Chat and smart fill'], array_column($response->json('sent'), 'what'));
        $this->assertNotEmpty($response->json('never'));
        $this->assertStringNotContainsString('Digikon', $response->getContent());
    }

    public function test_turning_them_off_stops_every_helper_for_the_owner_and_the_clients_until_they_are_turned_on_again(): void
    {
        $this->actingAs($this->owner)->putJson('/api/agency/ai-settings', ['enabled' => false])->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('available', true);

        $this->assertFalse(AiAccess::allows($this->owner->fresh()));
        $this->assertFalse(AiAccess::allows($this->client->fresh()));
        $this->actingAs($this->client)->getJson('/api/agency/ticket-draft')->assertJsonPath('available', false);
        $this->actingAs($this->client)->postJson('/api/assistant/talk', ['message' => 'banana weather'])->assertNotFound();
        $this->actingAs($this->owner)->postJson('/api/agency/ticket-draft', ['title' => 'Fix the header'])->assertNotFound();

        $this->actingAs($this->owner)->putJson('/api/agency/ai-settings', ['enabled' => true])->assertOk()->assertJsonPath('enabled', true);
        $this->assertTrue(AiAccess::allows($this->client->fresh()));
    }

    public function test_an_agency_that_is_not_offered_the_helpers_cannot_turn_them_on(): void
    {
        config(['ai.agencies' => '999']);

        $this->actingAs($this->owner)->getJson('/api/agency/ai-settings')->assertOk()->assertJsonPath('available', false)->assertJsonPath('enabled', false);
        $this->actingAs($this->owner)->putJson('/api/agency/ai-settings', ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertTrue((bool) $this->agency->fresh()->ai_helper_enabled);
    }

    public function test_one_agency_cannot_change_another_and_only_owners_may_use_it(): void
    {
        $other = Agency::create(['name' => 'Contoso']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);

        $this->actingAs($theirs)->putJson('/api/agency/ai-settings', ['enabled' => false])->assertOk();

        $this->assertTrue((bool) $this->agency->fresh()->ai_helper_enabled);
        $this->assertFalse((bool) $other->fresh()->ai_helper_enabled);
        $this->actingAs($this->client)->getJson('/api/agency/ai-settings')->assertForbidden();
        $this->actingAs($this->client)->putJson('/api/agency/ai-settings', ['enabled' => false])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->getJson('/api/agency/ai-settings')->assertForbidden();
        $this->actingAs($this->owner)->putJson('/api/agency/ai-settings', ['enabled' => 'maybe'])->assertUnprocessable();
    }
}
