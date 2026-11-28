<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\AttendanceNetwork;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\User;
use App\Services\Attendance\AccessGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Punch access rules: network and device checks per policy group, the review queue and the safety rails around them. */
class AttendanceAccessTest extends TestCase
{
    use RefreshDatabase;

    private const OFFICE = '203.0.113.9';

    private const HOME = '198.51.100.5';

    private User $employee;

    private User $admin;

    private AttendancePolicyGroup $office;

    protected function setUp(): void
    {
        parent::setUp();
        AttendanceSetting::current()->update(['auto_close_hours' => 4, 'start_time' => '09:00', 'end_time' => '18:00', 'workdays' => [1, 2, 3, 4, 5], 'timezone' => 'UTC']);
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Eli Employee']);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin']);
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00', 'UTC'));

        $this->office = AttendancePolicyGroup::query()->create(['name' => 'Office', 'network_mode' => 'flag', 'staged_since' => now()->subDays(3)]);
        $this->office->networks()->create(['label' => 'HQ', 'cidr' => '203.0.113.0/24']);
        AttendanceSchedule::query()->create(['user_id' => $this->employee->id, 'policy_group_id' => $this->office->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function punchFrom(string $ip, string $path = '/api/attendance/check-in', array $body = [], ?string $device = null)
    {
        $this->defaultCookies = []; // each call is one browser: it only carries the cookie it is given
        $client = $this->actingAs(User::query()->findOrFail($this->employee->id))->withServerVariables(['REMOTE_ADDR' => $ip]);
        if ($device !== null) {
            $client = $client->withCredentials()->withCookie(AccessGuard::COOKIE, $device); // JSON calls only carry cookies with credentials
        }

        return $client->postJson($path, $body);
    }

    private function asAdmin(string $ip = self::OFFICE)
    {
        return $this->actingAs(User::query()->findOrFail($this->admin->id))->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_nothing_is_enforced_for_people_in_the_default_group(): void
    {
        AttendanceSchedule::query()->where('user_id', $this->employee->id)->update(['policy_group_id' => null]);

        $this->punchFrom(self::HOME)->assertOk()->assertJsonPath('state', 'working');
        $event = AttendanceEvent::query()->firstOrFail();
        $this->assertSame('exempt', $event->network_status);
        $this->assertSame('none', $event->review_status);
    }

    public function test_flag_accepts_an_outside_punch_and_marks_it_for_review(): void
    {
        $this->punchFrom(self::HOME)->assertOk()->assertJsonPath('state', 'working')->assertJsonPath('access.network.status', 'outside');
        $event = AttendanceEvent::query()->firstOrFail();
        $this->assertSame(self::HOME, $event->ip);
        $this->assertSame('outside', $event->network_status);
        $this->assertSame('pending', $event->review_status);
    }

    public function test_a_punch_from_an_approved_network_is_clean(): void
    {
        $this->punchFrom(self::OFFICE)->assertOk()->assertJsonPath('access.network.status', 'inside');
        $this->assertSame('none', AttendanceEvent::query()->firstOrFail()->review_status);
    }

    public function test_a_repeated_punch_does_not_write_a_second_event(): void
    {
        $this->punchFrom(self::OFFICE)->assertOk();
        $this->punchFrom(self::OFFICE)->assertOk()->assertJsonPath('repeated', true);
        $this->assertSame(1, AttendanceEvent::query()->count());
    }

    public function test_block_refuses_the_punch_and_keeps_a_trace(): void
    {
        $this->office->update(['network_mode' => 'block']);

        $this->punchFrom(self::HOME)->assertStatus(422)->assertJsonValidationErrors('access');
        $this->assertSame(0, AttendanceRecord::query()->count());
        $this->assertSame('blocked', AttendanceEvent::query()->firstOrFail()->outcome);

        $this->punchFrom(self::OFFICE)->assertOk();
    }

    public function test_reason_mode_asks_why_then_accepts_and_flags(): void
    {
        $this->office->update(['network_mode' => 'reason']);

        $this->punchFrom(self::HOME)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame(0, AttendanceRecord::query()->count());

        $this->punchFrom(self::HOME, body: ['reason' => 'Client site visit'])->assertOk();
        $event = AttendanceEvent::query()->firstOrFail();
        $this->assertSame('Client site visit', $event->reason);
        $this->assertSame('pending', $event->review_status);
    }

    public function test_a_group_with_no_networks_never_locks_anyone_out(): void
    {
        AttendanceNetwork::query()->delete();
        $this->office->update(['network_mode' => 'block']);

        $this->punchFrom(self::HOME)->assertOk();
    }

    public function test_the_kill_switch_turns_every_rule_off(): void
    {
        $this->office->update(['network_mode' => 'block']);
        $this->asAdmin()->putJson('/api/admin/attendance/access/enabled', ['enabled' => false])->assertOk();

        $this->punchFrom(self::HOME)->assertOk();
        $this->assertDatabaseHas('attendance_access_audits', ['action' => 'kill_switch']);
    }

    public function test_the_first_device_is_trusted_the_second_is_reviewed_and_a_third_is_refused(): void
    {
        $this->office->update(['network_mode' => 'off', 'device_mode' => 'block', 'device_limit' => 2, 'checked_actions' => ['check_in', 'check_out', 'break_start', 'break_end']]);

        $first = $this->punchFrom(self::OFFICE);
        $first->assertOk();
        $tokenA = $first->getCookie(AccessGuard::COOKIE)?->getValue();
        $this->assertNotEmpty($tokenA);
        $this->assertSame('known', AttendanceEvent::query()->firstOrFail()->device_status);

        // The same browser again is simply known.
        $this->punchFrom(self::OFFICE, '/api/attendance/break/start', device: $tokenA)->assertOk();
        $this->assertSame(1, AttendanceDevice::query()->count());

        // A second browser is within the limit: accepted, and shown for review once.
        $second = $this->punchFrom(self::OFFICE, '/api/attendance/break/end');
        $second->assertOk();
        $this->assertSame(2, AttendanceDevice::query()->count());
        $this->assertSame('new', AttendanceEvent::query()->latest('id')->firstOrFail()->device_status);
        $this->assertSame('pending', AttendanceEvent::query()->latest('id')->firstOrFail()->review_status);

        // A third one is over the limit: refused, but waiting for approval.
        $this->punchFrom(self::OFFICE, '/api/attendance/break/start')->assertStatus(422)->assertJsonValidationErrors('access');
        $pending = AttendanceDevice::query()->whereNull('approved_at')->firstOrFail();

        $this->asAdmin()->postJson("/api/admin/attendance/access/devices/{$pending->id}/approve")->assertOk();
        $this->assertNotNull($pending->fresh()->approved_at);
    }

    public function test_an_employee_can_remove_their_own_device_and_not_someone_elses(): void
    {
        $this->office->update(['network_mode' => 'off', 'device_mode' => 'flag']);
        $this->punchFrom(self::OFFICE)->assertOk();
        $device = AttendanceDevice::query()->firstOrFail();
        $other = User::factory()->create(['role' => Role::Employee]);
        $theirs = AttendanceDevice::query()->create(['user_id' => $other->id, 'token_hash' => hash('sha256', 'x'), 'label' => 'Chrome on Windows', 'approved_at' => now(), 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $this->actingAs(User::query()->findOrFail($this->employee->id))->deleteJson("/api/attendance/devices/{$theirs->id}")->assertForbidden();
        $this->actingAs(User::query()->findOrFail($this->employee->id))->getJson('/api/attendance/devices')->assertOk()->assertJsonCount(1, 'devices');
        $this->actingAs(User::query()->findOrFail($this->employee->id))->deleteJson("/api/attendance/devices/{$device->id}")->assertOk();
        // Switched off, not erased: the history stays.
        $this->assertNotNull($device->fresh()->revoked_at);
        $this->actingAs(User::query()->findOrFail($this->employee->id))->getJson('/api/attendance/devices')->assertJsonCount(0, 'devices');
        $this->assertDatabaseHas('attendance_access_audits', ['action' => 'device_removed_by_employee']);
    }

    public function test_removing_or_clearing_a_browser_does_not_open_the_door_to_a_new_one(): void
    {
        $this->office->update(['network_mode' => 'off', 'device_mode' => 'block', 'device_limit' => 1, 'checked_actions' => ['check_in', 'break_start']]);
        $this->punchFrom(self::OFFICE)->assertOk();
        $trusted = AttendanceDevice::query()->firstOrFail();
        $this->punchFrom(self::OFFICE, '/api/attendance/break/start')->assertStatus(422);

        // The employee removes the trusted browser, then punches from another one: still refused.
        $this->actingAs(User::query()->findOrFail($this->employee->id))->deleteJson("/api/attendance/devices/{$trusted->id}")->assertOk();
        $this->punchFrom(self::OFFICE, '/api/attendance/break/start')->assertStatus(422)->assertJsonValidationErrors('access');
        $this->punchFrom(self::OFFICE, '/api/attendance/break/start')->assertStatus(422);
        // Repeated refused tries share one waiting entry instead of piling up.
        $this->assertSame(1, AttendanceDevice::query()->whereNull('approved_at')->count());
        $this->asAdmin()->getJson('/api/admin/attendance/access/review?status=blocked')->assertOk()->assertJsonCount(3, 'events')->assertJsonPath('events.0.outcome', 'blocked');

        $waiting = AttendanceDevice::query()->whereNull('approved_at')->firstOrFail();
        $this->asAdmin()->postJson("/api/admin/attendance/access/devices/{$waiting->id}/approve")->assertOk();
    }

    public function test_the_proxy_setting_comes_from_config(): void
    {
        config(['attendance.trusted_proxies' => '*']);
        (new \App\Providers\AppServiceProvider($this->app))->boot();

        $this->actingAs(User::query()->findOrFail($this->employee->id))->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('X-Forwarded-For', self::HOME)->postJson('/api/attendance/check-in')->assertOk();
        $this->assertSame(self::HOME, AttendanceEvent::query()->firstOrFail()->ip);
        \Illuminate\Http\Middleware\TrustProxies::flushState();
    }

    public function test_a_revoked_device_is_treated_as_unregistered(): void
    {
        $this->office->update(['network_mode' => 'off', 'device_mode' => 'block', 'checked_actions' => ['check_in', 'break_start']]);
        $token = $this->punchFrom(self::OFFICE)->getCookie(AccessGuard::COOKIE)?->getValue();
        $device = AttendanceDevice::query()->firstOrFail();

        $this->asAdmin()->deleteJson("/api/admin/attendance/access/devices/{$device->id}")->assertOk();
        $this->punchFrom(self::OFFICE, '/api/attendance/break/start', device: $token)->assertStatus(422);
    }

    public function test_the_end_of_day_note_is_required_at_check_out_when_the_group_asks(): void
    {
        $this->office->update(['network_mode' => 'off', 'require_day_note' => true]);
        $this->punchFrom(self::OFFICE)->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00', 'UTC'));

        $this->punchFrom(self::OFFICE, '/api/attendance/check-out')->assertStatus(422)->assertJsonValidationErrors('day_note');
        $this->punchFrom(self::OFFICE, '/api/attendance/check-out', ['day_note' => 'Finished the login page'])->assertOk()->assertJsonPath('state', 'finished');
        $this->assertSame('Finished the login page', AttendanceEvent::query()->where('action', 'check_out')->firstOrFail()->day_note);
    }

    public function test_only_the_configured_punches_are_checked(): void
    {
        $this->office->update(['network_mode' => 'block']); // default: check-in and check-out only
        $this->punchFrom(self::OFFICE)->assertOk();

        $this->punchFrom(self::HOME, '/api/attendance/break/start')->assertOk();
    }

    // ---------------------------------------------------------------- admin

    public function test_a_new_group_starts_in_flag_and_a_default_group_exists(): void
    {
        $this->assertTrue(AttendancePolicyGroup::defaultGroup()->is_default);
        $this->asAdmin()->postJson('/api/admin/attendance/access/groups', ['name' => 'Remote'])->assertCreated()->assertJsonPath('group.network_mode', 'flag');
        $this->asAdmin()->postJson('/api/admin/attendance/access/groups', ['name' => 'Remote'])->assertStatus(422);
    }

    public function test_block_needs_a_day_in_flag_first_and_an_allowed_connection(): void
    {
        $fresh = AttendancePolicyGroup::query()->create(['name' => 'Fresh', 'network_mode' => 'flag', 'staged_since' => now()]);
        $this->asAdmin()->putJson("/api/admin/attendance/access/groups/{$fresh->id}", ['network_mode' => 'block'])->assertStatus(422)->assertJsonValidationErrors('network_mode');

        // Staged long enough, but the saving admin would lock themselves out.
        $this->asAdmin(self::HOME)->putJson("/api/admin/attendance/access/groups/{$this->office->id}", ['network_mode' => 'block'])->assertStatus(422)->assertJsonValidationErrors('network_mode');
        $this->asAdmin(self::HOME)->putJson("/api/admin/attendance/access/groups/{$this->office->id}", ['network_mode' => 'block', 'confirm_lockout' => true])->assertOk();
        $this->assertSame('block', $this->office->fresh()->network_mode);
    }

    public function test_networks_are_validated_and_too_wide_ranges_are_refused(): void
    {
        $url = "/api/admin/attendance/access/groups/{$this->office->id}/networks";
        $this->asAdmin()->postJson($url, ['label' => 'Annex', 'cidr' => '192.0.2.10'])->assertCreated()->assertJsonPath('network.cidr', '192.0.2.10/32');
        $this->asAdmin()->postJson($url, ['label' => 'Everything', 'cidr' => '0.0.0.0/0'])->assertStatus(422)->assertJsonValidationErrors('cidr');
        $this->asAdmin()->postJson($url, ['label' => 'Wide', 'cidr' => '10.0.0.0/8'])->assertStatus(422);
        $this->asAdmin()->postJson($url, ['label' => 'Bad', 'cidr' => 'not-an-ip'])->assertStatus(422);
        $this->asAdmin()->postJson($url, ['label' => 'V6', 'cidr' => '2001:db8::/48'])->assertCreated();
    }

    public function test_network_matching_handles_ipv6_and_ipv4_in_ipv6(): void
    {
        $group = AttendancePolicyGroup::query()->create(['name' => 'V6']);
        $group->networks()->create(['label' => 'v6', 'cidr' => '2001:db8::/48']);
        $group->networks()->create(['label' => 'v4', 'cidr' => '203.0.113.0/24']);

        $this->assertSame('inside', AccessGuard::networkStatus($group, '2001:db8:0:1::5'));
        $this->assertSame('outside', AccessGuard::networkStatus($group, '2001:db9::1'));
        $this->assertSame('inside', AccessGuard::networkStatus($group, '203.0.113.200'));
        $this->assertSame('unknown', AccessGuard::networkStatus($group, null));
    }

    public function test_members_can_be_assigned_and_the_page_lists_groups_and_counts(): void
    {
        $remote = AttendancePolicyGroup::query()->create(['name' => 'Remote']);
        $this->asAdmin()->putJson("/api/admin/attendance/access/groups/{$remote->id}/members", ['user_ids' => [$this->employee->id]])->assertOk();
        $this->assertSame($remote->id, AttendancePolicyGroup::forUser($this->employee)->id);

        $this->asAdmin()->getJson('/api/admin/attendance/access')->assertOk()
            ->assertJsonPath('my_ip', self::OFFICE)
            ->assertJsonFragment(['name' => 'Remote', 'member_count' => 1]);

        $this->asAdmin()->deleteJson("/api/admin/attendance/access/groups/{$remote->id}")->assertOk();
        $this->assertTrue(AttendancePolicyGroup::forUser($this->employee)->is_default);
        $this->asAdmin()->deleteJson('/api/admin/attendance/access/groups/'.AttendancePolicyGroup::defaultGroup()->id)->assertStatus(422);
    }

    public function test_review_queue_approve_reject_and_preview(): void
    {
        $this->punchFrom(self::HOME)->assertOk();
        $event = AttendanceEvent::query()->firstOrFail();

        $this->asAdmin()->getJson('/api/admin/attendance/access/review')->assertOk()->assertJsonPath('events.0.employee.name', 'Eli Employee');
        $this->asAdmin()->getJson("/api/admin/attendance/access/groups/{$this->office->id}/preview")->assertOk()->assertJsonPath('outside_network', 1)->assertJsonPath('punches', 1);

        $this->asAdmin()->postJson("/api/admin/attendance/access/review/{$event->id}/reject", [])->assertStatus(422); // a rejection needs a note
        $this->asAdmin()->postJson("/api/admin/attendance/access/review/{$event->id}/approve")->assertOk();
        $this->assertSame('approved', $event->fresh()->review_status);
        $this->asAdmin()->postJson("/api/admin/attendance/access/review/{$event->id}/approve")->assertStatus(422);

        $this->asAdmin()->postJson("/api/admin/attendance/access/groups/{$this->office->id}/test", ['ip' => self::OFFICE])->assertOk()->assertJsonPath('status', 'inside');
    }

    public function test_only_admins_manage_access_and_only_employees_punch(): void
    {
        $this->actingAs(User::query()->findOrFail($this->employee->id))->getJson('/api/admin/attendance/access')->assertForbidden();
        $this->actingAs(User::query()->findOrFail($this->admin->id))->postJson('/api/attendance/check-in')->assertForbidden();
    }

    public function test_today_reports_what_the_employee_would_see(): void
    {
        $this->actingAs(User::query()->findOrFail($this->employee->id))->withServerVariables(['REMOTE_ADDR' => self::HOME])
            ->getJson('/api/attendance/today')->assertOk()
            ->assertJsonPath('access.group', 'Office')->assertJsonPath('access.network.mode', 'flag')->assertJsonPath('access.network.status', 'outside');
    }
}
