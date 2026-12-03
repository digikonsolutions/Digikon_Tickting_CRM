<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\BrowserHistoryEvent;
use App\Models\EmployeeActivityLog;
use App\Models\EmployeeAssignment;
use App\Models\MonitoringConsent;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkSession;
use App\Models\WorkSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** What an agency owner may see of an assigned employee's history and snapshots, and everything they may not. */
class AgencyMonitoringTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    private User $worker;

    private int $event = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['monitoring.agency_sharing_since' => '4.0', 'monitoring.version' => '4.1']);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'UTC'));
        $this->buildFixture();
        $this->worker = $this->u['employee'];
        // Assigned on the 1st; accepted the notice that shares with the agency on the 5th.
        EmployeeAssignment::query()->update(['started_at' => '2026-12-01 00:00:00']);
        $this->consent('3.0', '2026-11-20 09:00:00');
        $this->consent('4.1', '2026-12-05 09:00:00');
    }

    private function consent(string $version, string $at): void
    {
        MonitoringConsent::create(['user_id' => $this->worker->id, 'policy_version' => $version, 'accepted_at' => $at]);
    }

    private function visit(string $at, string $domain, array $extra = []): void
    {
        BrowserHistoryEvent::query()->insert([
            'user_id' => $this->worker->id, 'client_event_id' => 'e'.++$this->event, 'event_type' => 'navigated', 'tab_session_id' => 's',
            'url' => "https://{$domain}/page", 'domain' => $domain, 'title' => $domain, 'duration_seconds' => 60, 'occurred_at' => $at, ...$extra,
        ]);
    }

    private function snapshot(string $at, string $domain, array $extra = []): WorkSnapshot
    {
        $path = "snapshots/{$domain}-".++$this->event.'.jpg';
        Storage::disk('local')->put($path, 'picture');

        return WorkSnapshot::create(['user_id' => $this->worker->id, 'captured_at' => $at, 'domain' => $domain, 'disk' => 'local', 'path' => $path, 'mime' => 'image/jpeg', 'size_bytes' => 7, ...$extra]);
    }

    private function log(string $at, string $type = 'login'): void
    {
        EmployeeActivityLog::query()->insert(['employee_id' => $this->worker->id, 'event_type' => $type, 'occurred_at' => $at, 'ip_address' => '203.0.113.9', 'user_agent' => 'SecretBrowser']);
    }

    private function owner(string $path)
    {
        return $this->actingAs($this->u['owner'])->getJson("/api/agency/monitoring/{$path}");
    }

    public function test_history_and_snapshots_show_only_what_was_recorded_after_the_employee_accepted(): void
    {
        // The 3rd: assigned, but still under the notice that said administrators only.
        $this->visit('2026-12-03 10:00:00', 'before.example');
        $old = $this->snapshot('2026-12-03 10:00:00', 'before.example');
        $this->visit('2026-12-06 10:00:00', 'after.example');
        $new = $this->snapshot('2026-12-06 10:00:00', 'after.example');

        $browsing = $this->owner('browsing?from=2026-12-01&to=2026-12-10')->assertOk();
        $this->assertSame(['after.example'], collect($browsing->json('visits'))->pluck('domain')->all());
        $this->assertSame(['after.example'], collect($browsing->json('top_sites'))->pluck('domain')->all());
        $this->assertSame([$new->id], collect($this->owner('snapshots?from=2026-12-01&to=2026-12-10')->json('snapshots'))->pluck('id')->all());
        $this->actingAs($this->u['owner'])->get("/api/agency/monitoring/snapshots/{$old->id}/image")->assertNotFound();
    }

    public function test_without_the_new_acceptance_nothing_is_shared_but_work_activity(): void
    {
        MonitoringConsent::query()->where('policy_version', '4.1')->delete();
        $this->visit('2026-12-06 10:00:00', 'after.example');
        $picture = $this->snapshot('2026-12-06 10:00:00', 'after.example');
        $this->log('2026-12-06 09:00:00');

        $this->owner('overview')->assertOk()
            ->assertJsonPath('totals.employees', 1)->assertJsonPath('totals.sharing', 0)
            ->assertJsonPath('totals.pages', 0)->assertJsonPath('totals.snapshots', 0)
            ->assertJsonPath('employees.0.shared_since', null);
        $this->owner('browsing')->assertJsonCount(0, 'visits');
        $this->owner('snapshots')->assertJsonCount(0, 'snapshots');
        $this->actingAs($this->u['owner'])->get("/api/agency/monitoring/snapshots/{$picture->id}/image")->assertNotFound();
        $this->owner('activity')->assertJsonCount(1, 'events');
    }

    public function test_nothing_from_before_the_assignment_or_from_another_agencys_work_is_shown(): void
    {
        $other = Agency::create(['name' => 'Other', 'ticket_prefix' => 'OTHR']);
        $theirs = WorkItem::create(['agency_id' => $other->id, 'title' => 'Theirs', 'description' => 'x', 'estimated_hours' => 1, 'start_date' => '2026-12-07', 'due_date' => '2026-12-09', 'status' => 'scheduled', 'employee_id' => $this->worker->id]);
        $this->visit('2026-12-06 10:00:00', 'mine.example', ['work_item_id' => $this->project->id]);
        $this->visit('2026-12-06 11:00:00', 'theirs.example', ['work_item_id' => $theirs->id]);
        $this->snapshot('2026-12-06 11:00:00', 'theirs.example', ['work_item_id' => $theirs->id]);
        $this->log('2026-11-25 09:00:00');
        $this->log('2026-12-02 09:00:00');

        $this->assertSame(['mine.example'], collect($this->owner('browsing')->json('visits'))->pluck('domain')->all());
        $this->owner('snapshots')->assertJsonCount(0, 'snapshots');
        $this->owner('activity?from=2026-11-20&to=2026-12-10')->assertJsonCount(1, 'events');
    }

    public function test_an_ended_assignment_shows_nothing(): void
    {
        $this->visit('2026-12-06 10:00:00', 'after.example');
        $picture = $this->snapshot('2026-12-06 10:00:00', 'after.example');
        EmployeeAssignment::query()->update(['status' => 'ended', 'ended_at' => now(), 'active_employee_id' => null]);

        $this->owner('overview')->assertOk()->assertJsonPath('totals.employees', 0)->assertJsonPath('totals.pages', 0);
        $this->owner('browsing')->assertJsonCount(0, 'visits');
        $this->owner("browsing?employee_id={$this->worker->id}")->assertNotFound();
        $this->actingAs($this->u['owner'])->get("/api/agency/monitoring/snapshots/{$picture->id}/image")->assertNotFound();
    }

    public function test_only_the_owner_of_this_agency_may_look(): void
    {
        $picture = $this->snapshot('2026-12-06 10:00:00', 'after.example');
        $outsider = $this->outsider();
        foreach (['overview', 'browsing', 'snapshots', 'activity'] as $path) {
            foreach (['client', 'other', 'employee', 'admin'] as $who) {
                $this->actingAs($this->u[$who])->getJson("/api/agency/monitoring/{$path}")->assertForbidden();
            }
        }
        $this->actingAs($outsider)->getJson('/api/agency/monitoring/snapshots')->assertOk()->assertJsonCount(0, 'snapshots');
        $this->actingAs($outsider)->getJson("/api/agency/monitoring/browsing?employee_id={$this->worker->id}")->assertNotFound();
        $this->actingAs($outsider)->get("/api/agency/monitoring/snapshots/{$picture->id}/image")->assertNotFound();
        $this->actingAs($this->u['client'])->get("/api/agency/monitoring/snapshots/{$picture->id}/image")->assertForbidden();
        // The administrator's own routes stay closed to agencies.
        $this->actingAs($this->u['owner'])->get("/api/admin/browser-history/snapshots/{$picture->id}/image")->assertForbidden();

        $this->u['owner']->agency->update(['status' => 'suspended']);
        $this->owner('overview')->assertForbidden();
    }

    public function test_opening_a_picture_is_recorded_and_never_cached(): void
    {
        $picture = $this->snapshot('2026-12-06 10:00:00', 'after.example');

        $response = $this->actingAs($this->u['owner'])->get("/api/agency/monitoring/snapshots/{$picture->id}/image")->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(1, AuditLog::query()->where('action', 'viewed_snapshot')->where('user_id', $this->u['owner']->id)->count());
    }

    public function test_the_report_adds_up_and_never_carries_connection_details(): void
    {
        WorkSession::create(['employee_id' => $this->worker->id, 'started_at' => '2026-12-06 09:00:00', 'last_heartbeat_at' => '2026-12-06 10:10:00', 'active_seconds' => 3600, 'idle_seconds' => 600]);
        $this->visit('2026-12-06 10:00:00', 'a.example');
        $this->visit('2026-12-06 10:05:00', 'a.example');
        $this->visit('2026-12-07 10:00:00', 'b.example');
        $this->snapshot('2026-12-06 10:00:00', 'a.example');
        $this->log('2026-12-06 09:00:00');

        $this->owner('overview?from=2026-12-01&to=2026-12-10')->assertOk()
            ->assertJsonPath('totals.sharing', 1)->assertJsonPath('totals.active_seconds', 3600)->assertJsonPath('totals.idle_seconds', 600)
            ->assertJsonPath('totals.browsing_seconds', 180)->assertJsonPath('totals.pages', 3)->assertJsonPath('totals.snapshots', 1)
            ->assertJsonPath('top_sites.0', ['domain' => 'a.example', 'visits' => 2, 'seconds' => 120])
            ->assertJsonCount(1, 'latest_snapshots');
        $activity = $this->owner('activity')->assertOk()->getContent();
        $this->assertStringNotContainsString('203.0.113.9', $activity);
        $this->assertStringNotContainsString('SecretBrowser', $activity);
        $this->owner('overview?from=2026-01-01&to=2026-12-10')->assertUnprocessable();
    }

    public function test_the_notice_employees_accept_says_the_agency_owner_can_see_it(): void
    {
        $notice = require config_path('monitoring.php');

        $this->assertTrue(version_compare($notice['version'], $notice['agency_sharing_since'], '>='));
        $this->assertStringContainsString('owner of the agency', $notice['short_summary']);
        $this->assertStringNotContainsString('administrators only', json_encode($notice));
    }
}
