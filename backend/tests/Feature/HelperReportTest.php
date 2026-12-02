<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\SuggestionOutcome;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The owner's counts of how the ticket helpers did: their own agency only, counts only, owners only. */
class HelperReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_the_agencys_own_suggestions_drafts_and_uses_and_nothing_else(): void
    {
        $mine = Agency::create(['name' => 'Northwind']);
        $other = Agency::create(['name' => 'Contoso']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $mine->id, 'is_active' => true]);
        $theirOwner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        foreach ([true, true, true, false] as $accepted) {
            SuggestionOutcome::create(['agency_id' => $mine->id, 'user_id' => $owner->id, 'project_accepted' => $accepted, 'decided_at' => now()]);
        }
        SuggestionOutcome::create(['agency_id' => $mine->id, 'user_id' => $owner->id, 'project_accepted' => null, 'draft_changes' => [], 'decided_at' => now()]);
        SuggestionOutcome::create(['agency_id' => $mine->id, 'user_id' => $owner->id, 'project_accepted' => null, 'draft_changes' => ['hours', 'title'], 'decided_at' => now()]);
        SuggestionOutcome::create(['agency_id' => $other->id, 'user_id' => $theirOwner->id, 'project_accepted' => true, 'decided_at' => now()]);
        AiUsage::create(['agency_id' => $mine->id, 'user_id' => $owner->id, 'purpose' => 'ticket_draft', 'driver' => 'fake', 'model' => 'x', 'input_hash' => 'a', 'status' => 'ok', 'cost_usd' => 0]);
        AiUsage::create(['agency_id' => $mine->id, 'user_id' => $owner->id, 'purpose' => 'ticket_draft', 'driver' => 'fake', 'model' => 'x', 'input_hash' => 'b', 'status' => 'failed', 'cost_usd' => 0]);
        AiUsage::create(['agency_id' => $other->id, 'user_id' => $theirOwner->id, 'purpose' => 'chat_talk', 'driver' => 'fake', 'model' => 'x', 'input_hash' => 'c', 'status' => 'ok', 'cost_usd' => 0]);

        $report = $this->actingAs($owner)->getJson('/api/agency/helper-report')->assertOk();

        $report->assertJsonPath('has_data', true)->assertJsonPath('projects', ['decided' => 4, 'accepted' => 3, 'rate' => 75])
            ->assertJsonPath('drafts.used', 2)->assertJsonPath('drafts.unchanged', 1)->assertJsonPath('drafts.changed.hours', 1)
            ->assertJsonPath('uses', [['label' => 'Ticket drafts', 'ok' => 1, 'failed' => 1]])
            // Two drafts used at the assumed 6 minutes each; nothing else counts.
            ->assertJsonPath('saved', ['minutes' => 12, 'parts' => [['label' => 'ticket drafts used', 'count' => 2, 'each' => 6]]]);
        $this->assertStringNotContainsString('Contoso', $report->getContent());
    }

    public function test_an_agency_with_nothing_yet_has_no_data_and_only_owners_may_read_it(): void
    {
        $agency = Agency::create(['name' => 'Northwind']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        $client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $agency->id, 'is_active' => true]);

        $this->getJson('/api/agency/helper-report')->assertUnauthorized();
        $this->actingAs($client)->getJson('/api/agency/helper-report')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->getJson('/api/agency/helper-report')->assertForbidden();
        $this->actingAs($owner)->getJson('/api/agency/helper-report')->assertOk()->assertJsonPath('has_data', false)->assertJsonPath('projects.rate', null);
    }
}
