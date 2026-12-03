<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceEvent;
use App\Models\AttendancePhone;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Notifications\AttendanceNotice;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\FakePhone;
use Tests\TestCase;

/** Phone check-in: set-up, approval, signed punches, the four modes, exemptions, and what must be refused. */
class PhoneCheckInTest extends TestCase
{
    use RefreshDatabase;

    private const ANDROID = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile Safari/537.36'];

    private User $employee;

    private User $admin;

    /** Made up afresh for every test, so no password is written anywhere. */
    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.passkey' => ['name' => 'Test', 'rp_id' => 'localhost', 'origins' => ['http://localhost:5173'], 'challenge_seconds' => 120, 'phones_only' => true]]);
        $this->at('2026-11-17 10:00');
        $this->password = \Illuminate\Support\Str::random(24);
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Eli Employee', 'is_active' => true, 'password' => $this->password]);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin', 'is_active' => true]);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Karachi'));
        // Frozen time never moves the limiter's window on, so start each moment with a clean count.
        RateLimiter::clear(md5('attendance-phone'.'phone|'.($this->employee->id ?? '')));
    }

    private function mode(string $mode): void
    {
        $group = AttendancePolicyGroup::defaultGroup();
        $group->forceFill(['phone_mode' => $mode, 'phone_staged_since' => now()->subDays(3)])->save();
    }

    private function setUpPhone(FakePhone $phone, ?User $who = null): int
    {
        $who ??= $this->employee;
        $step = $this->actingAs($who)->postJson('/api/attendance/phones/options', ['password' => $this->password], self::ANDROID)->assertOk()->json();

        return $this->postJson('/api/attendance/phones', ['challenge_id' => $step['challenge_id'], 'credential' => $phone->create($step['options'])], self::ANDROID)
            ->assertCreated()->assertJsonPath('phone.state', 'pending')->json('phone.id');
    }

    private function approve(int $id): void
    {
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/access/phones/{$id}/approve")->assertOk();
    }

    /** @return array<string, mixed> */
    private function proof(FakePhone $phone, string $action = 'check_in'): array
    {
        $step = $this->actingAs($this->employee)->postJson('/api/attendance/phone-challenge', ['action' => $action])->assertOk()->assertJsonPath('needed', true)->json();

        return ['challenge_id' => $step['challenge_id'], 'credential' => $phone->sign($step['options'])];
    }

    public function test_a_phone_is_set_up_approved_and_then_confirms_attendance(): void
    {
        $this->mode('block');
        $phone = new FakePhone;
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertUnprocessable()->assertJsonPath('errors.access.0', fn ($m) => str_starts_with($m, 'Set up your phone'));

        $this->actingAs($this->employee)->postJson('/api/attendance/phones/options', ['password' => 'wrong'])->assertUnprocessable();
        $id = $this->setUpPhone($phone);
        Notification::assertSentTo($this->admin, AttendanceNotice::class);
        Notification::assertSentTo($this->employee, AttendanceNotice::class);

        // Waiting is not approved.
        $this->postJson('/api/attendance/phone-challenge', ['action' => 'check_in'])->assertJsonPath('needed', false);
        $this->postJson('/api/attendance/check-in')->assertUnprocessable()->assertJsonPath('errors.access.0', 'Your phone is waiting for an administrator to approve it.');

        $this->approve($id);
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertUnprocessable();
        $proof = $this->proof($phone);
        $this->postJson('/api/attendance/check-in', ['phone' => $proof])->assertOk()->assertJsonPath('state', 'working')->assertJsonPath('access.phone.status', 'ready');
        $event = AttendanceEvent::query()->where('outcome', 'accepted')->sole();
        $this->assertSame(['verified', $id, 'platform', 'none'], [$event->verification, $event->phone_id, $event->attachment, $event->review_status]);

        // The same confirmation never counts twice.
        $this->at('2026-11-17 17:00');
        $this->postJson('/api/attendance/check-out', ['phone' => $proof])->assertUnprocessable();
        $this->assertNull(AttendanceRecord::query()->sole()->check_out_at);
        $out = $this->proof($phone, 'check_out');
        $this->postJson('/api/attendance/check-out', ['phone' => $out])->assertOk()->assertJsonPath('state', 'finished');
    }

    public function test_confirmations_that_must_not_be_accepted(): void
    {
        $this->mode('block');
        $phone = new FakePhone;
        $this->approve($this->setUpPhone($phone));
        $refused = fn (array $proof) => $this->actingAs($this->employee)->postJson('/api/attendance/check-in', ['phone' => $proof])->assertUnprocessable();

        // Made for another action.
        $refused($this->proof($phone, 'check_out'));
        // Too old.
        $old = $this->proof($phone);
        $this->at('2026-11-17 10:03');
        $refused($old);
        // The owner was not verified on the phone.
        $phone->userVerified = false;
        $refused($this->proof($phone));
        $phone->userVerified = true;
        // Answered for another website.
        $phone->origin = 'https://evil.example';
        $refused($this->proof($phone));
        $phone->origin = 'http://localhost:5173';
        $phone->rpId = 'evil.example';
        $refused($this->proof($phone));
        $phone->rpId = 'localhost';
        // A different key claiming to be this phone.
        $impostor = new FakePhone;
        $impostor->id = $phone->id;
        $impostor->counter = 50;
        $refused($this->proof($impostor));
        // A counter that went backwards.
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in', ['phone' => $this->proof($phone)])->assertOk();
        $phone->counter = 0;
        $this->postJson('/api/attendance/check-out', ['phone' => $this->proof($phone, 'check_out')])->assertUnprocessable();
        $this->assertSame(1, AttendanceRecord::query()->count());

        // Someone else's challenge is no use.
        $other = User::factory()->create(['role' => Role::Employee, 'is_active' => true, 'password' => $this->password]);
        $theirPhone = new FakePhone;
        $this->approve($this->setUpPhone($theirPhone, $other));
        $mine = $this->actingAs($this->employee)->postJson('/api/attendance/phone-challenge', ['action' => 'check_out'])->json();
        $this->actingAs($other)->postJson('/api/attendance/check-in', ['phone' => ['challenge_id' => $mine['challenge_id'], 'credential' => $theirPhone->sign($mine['options'])]])->assertUnprocessable();
    }

    public function test_flag_and_reason_modes_accept_and_mark(): void
    {
        $this->mode('flag');
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->assertDatabaseHas('attendance_events', ['verification' => 'unverified', 'review_status' => 'pending']);

        $this->mode('reason');
        $this->at('2026-11-17 17:00');
        $this->postJson('/api/attendance/check-out')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/attendance/check-out', ['reason' => 'Phone battery is dead.'])->assertOk();
    }

    public function test_one_touch_is_enough_when_a_note_is_asked_for(): void
    {
        $this->mode('block');
        AttendancePolicyGroup::defaultGroup()->update(['require_day_note' => true]);
        $phone = new FakePhone;
        $this->approve($this->setUpPhone($phone));
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in', ['phone' => $this->proof($phone)])->assertOk();

        $this->at('2026-11-17 17:00');
        $proof = $this->proof($phone, 'check_out');
        $this->postJson('/api/attendance/check-out', ['phone' => $proof])->assertUnprocessable()->assertJsonValidationErrors('day_note');
        $this->postJson('/api/attendance/check-out', ['phone' => $proof, 'day_note' => 'Finished the report.'])->assertOk();
    }

    public function test_exemptions_replacing_and_losing_a_phone(): void
    {
        $this->mode('block');
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/access/exemptions', ['user_id' => $this->employee->id, 'reason' => 'No smartphone.', 'ends_on' => '2026-11-17'])->assertCreated();
        $this->actingAs($this->employee)->postJson('/api/attendance/phone-challenge', ['action' => 'check_in'])->assertJsonPath('needed', false);
        $this->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('access.phone.status', 'exempt');
        $this->assertDatabaseHas('attendance_events', ['verification' => 'exempt', 'review_status' => 'pending']);
        // The day after its end date the check applies again.
        $this->at('2026-11-18 10:00');
        $this->postJson('/api/attendance/check-in')->assertUnprocessable();

        $first = new FakePhone;
        $firstId = $this->setUpPhone($first);
        $this->approve($firstId);
        $second = new FakePhone;
        $secondId = $this->setUpPhone($second);
        // Until the new one is approved the old one keeps working; then it is switched off.
        $this->actingAs($this->employee)->getJson('/api/attendance/phones')->assertJsonCount(2, 'phones');
        $this->approve($secondId);
        $this->assertNotNull(AttendancePhone::query()->find($firstId)->revoked_at);
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in', ['phone' => $this->proof($first)])->assertUnprocessable();

        $proof = $this->proof($second);
        $this->postJson("/api/attendance/phones/{$secondId}/lost")->assertOk();
        $this->postJson('/api/attendance/check-in', ['phone' => $proof])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/access/phones/{$secondId}/approve")->assertUnprocessable();
    }

    public function test_who_may_do_what_and_where_set_up_is_accepted(): void
    {
        $phone = new FakePhone;
        $id = $this->setUpPhone($phone);
        $other = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'is_active' => true]);
        $this->actingAs($other)->postJson("/api/attendance/phones/{$id}/lost")->assertNotFound();
        $this->getJson('/api/attendance/phones')->assertJsonCount(0, 'phones');
        foreach ([$this->employee, $owner] as $who) {
            $this->actingAs($who)->getJson('/api/admin/attendance/access/phones')->assertForbidden();
            $this->postJson("/api/admin/attendance/access/phones/{$id}/approve")->assertForbidden();
            $this->postJson('/api/admin/attendance/access/exemptions', ['user_id' => $this->employee->id, 'reason' => 'Mine.'])->assertForbidden();
        }
        $this->actingAs($owner)->getJson('/api/attendance/phones')->assertForbidden();
        // The stored key never goes out.
        $this->actingAs($this->admin)->getJson('/api/admin/attendance/access/phones')->assertOk()->assertJsonMissingPath('phones.0.record');

        // A computer cannot be set up as someone's phone.
        $this->at('2026-11-17 10:10');
        $step = $this->actingAs($this->employee)->postJson('/api/attendance/phones/options', ['password' => $this->password], self::ANDROID)->json();
        $this->postJson('/api/attendance/phones', ['challenge_id' => $step['challenge_id'], 'credential' => (new FakePhone)->create($step['options'])], ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0'])->assertUnprocessable();
        // Nor can a set-up answered without verifying the owner.
        $unverified = new FakePhone;
        $unverified->userVerified = false;
        $this->postJson('/api/attendance/phones', ['challenge_id' => $step['challenge_id'], 'credential' => $unverified->create($step['options'])], self::ANDROID)->assertUnprocessable();
    }

    public function test_the_approval_message_only_promises_a_phone_check_that_is_on(): void
    {
        $message = fn (bool $on) => fn (AttendanceNotice $n) => $n->payload['kind'] === 'phone_approved' && str_contains($n->payload['body'], 'does not ask for it yet') === ! $on;

        $this->approve($this->setUpPhone(new FakePhone));
        Notification::assertSentTo($this->employee, AttendanceNotice::class, $message(false));

        $this->mode('flag');
        $this->at('2026-11-17 10:10');
        $this->approve($this->setUpPhone(new FakePhone));
        Notification::assertSentTo($this->employee, AttendanceNotice::class, $message(true));
    }

    public function test_blocking_needs_a_day_of_flag_and_names_who_would_be_stopped(): void
    {
        $group = AttendancePolicyGroup::defaultGroup();
        $url = "/api/admin/attendance/access/groups/{$group->id}";
        $this->actingAs($this->admin)->putJson($url, ['phone_mode' => 'block'])->assertUnprocessable()->assertJsonValidationErrors('phone_mode');
        $this->putJson($url, ['phone_mode' => 'flag'])->assertOk()->assertJsonPath('group.phone_mode', 'flag');

        $this->at('2026-11-19 10:00');
        $this->putJson($url, ['phone_mode' => 'block'])->assertUnprocessable()->assertJsonPath('errors.phone_mode.0', fn ($m) => str_contains($m, 'Eli Employee'));
        $this->putJson($url, ['phone_mode' => 'block', 'confirm_lockout' => true])->assertOk();
        // The change log shows it, with who did it.
        $this->getJson('/api/admin/attendance/access/audits')->assertOk()->assertJsonPath('audits.0.actor', 'Ada Admin');

        // The master switch turns the phone check off with the other rules.
        $this->putJson('/api/admin/attendance/access/enabled', ['enabled' => false])->assertOk();
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->assertNull(AttendanceEvent::query()->sole()->verification);
    }
}
