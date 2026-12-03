<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\AdReportReady;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Ad accounts by invitation, monthly results with ad spend, and the monthly ad tasks. */
class AdAccountsTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $ads;

    private User $other;

    private Agency $agency;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2027-03-10 08:00:00');
        $this->admin = User::factory()->create(['name' => 'Admin', 'role' => Role::Admin]);
        $this->ads = $this->makeEmployee('Ada Ads');
        $this->ads->employeeProfile()->updateOrCreate([], ['department' => 'ads']);
        $this->other = $this->makeEmployee('Web Person');
        $this->agency = Agency::create(['name' => 'Acme']);
        $this->owner = $this->makeOwner($this->agency);
    }

    private function account(array $data = []): int
    {
        return $this->actingAs($this->owner)->postJson('/api/agency/ads/accounts', ['platform' => 'meta', 'name' => 'Acme store', 'monthly_budget' => 500, 'currency' => 'usd', ...$data])->assertCreated()->json('account.id');
    }

    public function test_an_owner_adds_an_account_without_any_password(): void
    {
        $this->actingAs($this->owner)->postJson('/api/agency/ads/accounts', ['platform' => 'meta', 'name' => 'Acme', 'note' => 'password: Hunter2222'])->assertStatus(422)->assertJsonValidationErrors('note');
        $id = $this->account();
        $this->actingAs($this->owner)->getJson('/api/agency/ads')->assertOk()->assertJsonPath('accounts.0.currency', 'USD')->assertJsonPath('accounts.0.access_status', 'waiting');
        $this->actingAs($this->owner)->patchJson("/api/agency/ads/accounts/{$id}", ['access_status' => 'active'])->assertStatus(422);
        $this->actingAs($this->owner)->patchJson("/api/agency/ads/accounts/{$id}", ['access_status' => 'invited'])->assertOk();

        $stranger = $this->makeOwner(Agency::create(['name' => 'Other']));
        $this->actingAs($stranger)->getJson('/api/agency/ads')->assertOk()->assertJsonPath('accounts', []);
        $this->actingAs($stranger)->patchJson("/api/agency/ads/accounts/{$id}", ['access_status' => 'ended'])->assertNotFound();
        $this->actingAs($this->other)->getJson('/api/agency/ads')->assertForbidden();
    }

    public function test_only_the_ads_team_and_the_admin_work_with_every_account(): void
    {
        $this->account();
        $this->actingAs($this->other)->getJson('/api/staff/ads')->assertNotFound();
        $this->actingAs($this->owner)->getJson('/api/staff/ads')->assertForbidden();
        $this->actingAs($this->ads)->getJson('/api/staff/ads')->assertOk()->assertJsonPath('accounts.0.agency', 'Acme');
        $this->actingAs($this->admin)->postJson('/api/staff/ads/accounts', ['agency_id' => $this->agency->id, 'platform' => 'google', 'name' => 'Search'])->assertCreated();
    }

    public function test_the_agency_sees_a_months_results_only_once_published(): void
    {
        $id = $this->account();
        $url = "/api/staff/ads/accounts/{$id}/reports";
        $this->actingAs($this->ads)->putJson("{$url}/2027-04", ['spend' => 1])->assertStatus(422);
        $report = $this->actingAs($this->ads)->putJson("{$url}/2027-02", ['spend' => 450, 'impressions' => 20000, 'clicks' => 400, 'leads' => 30, 'summary' => 'A good month.'])->assertOk()
            ->assertJsonPath('report.cost_per_lead', 15)->assertJsonPath('report.click_rate', 2)->json('report.id');
        $this->actingAs($this->owner)->getJson('/api/agency/ads')->assertJsonPath('accounts.0.reports', []);

        $this->actingAs($this->ads)->postJson("/api/staff/ads/reports/{$report}/publish")->assertOk();
        $this->actingAs($this->ads)->postJson("/api/staff/ads/reports/{$report}/publish")->assertOk();
        Notification::assertSentToTimes($this->owner, AdReportReady::class, 1);
        $this->actingAs($this->owner)->getJson('/api/agency/ads')->assertJsonPath('accounts.0.reports.0.spend', 450)->assertJsonPath('accounts.0.reports.0.leads', 30);
    }

    public function test_monthly_tasks_are_made_once_as_repeating_team_tasks(): void
    {
        $id = $this->account();
        $space = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'QA ads', 'members' => [['user_id' => $this->ads->id]]])->json('space.id');
        $list = $this->actingAs($this->admin)->postJson("/api/team/spaces/{$space}/lists", ['name' => 'Accounts'])->json('list.id');
        $url = "/api/staff/ads/accounts/{$id}/monthly-tasks";
        $this->actingAs($this->ads)->postJson($url, ['list_id' => $list])->assertForbidden();
        $this->actingAs($this->admin)->postJson($url, ['list_id' => $list])->assertCreated()->assertJsonPath('made', 3);
        $this->actingAs($this->admin)->postJson($url, ['list_id' => $list])->assertStatus(422);

        $tasks = TeamTask::query()->orderBy('id')->get();
        $this->assertSame(['2027-04-05', '2027-03-15', '2027-04-03'], $tasks->map(fn (TeamTask $t): string => $t->due_date->toDateString())->all());
        $this->assertSame(['monthly'], $tasks->pluck('repeat_every')->unique()->values()->all());
        $this->assertSame(3, $tasks[0]->checklist()->count());
    }
}
