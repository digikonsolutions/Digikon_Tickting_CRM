<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendancePhone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** The strict rules for the two attendance devices: the work computer and the phone. */
class DeviceRegistrationRulesTest extends TestCase
{
    use RefreshDatabase;

    private const DESKTOP = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0 Safari/537.36'];

    private const ANDROID = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile Safari/537.36'];

    private const PASSWORD = 'correct-horse-battery-staple-9';

    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.passkey' => ['name' => 'Test', 'rp_id' => 'localhost', 'origins' => ['http://localhost:5173'], 'challenge_seconds' => 120, 'phones_only' => true, 'max_new_per_day' => 3]]);
    }

    private function person(Role $role = Role::Employee): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true, 'agency_id' => null]);
        $user->forceFill(['password' => self::PASSWORD])->save();
        RateLimiter::clear(md5('attendance-phone'.'computer|'.$user->id));
        RateLimiter::clear(md5('attendance-phone'.'phone|'.$user->id));

        return $user;
    }

    private function device(User $user, string $kind, array $extra = []): AttendancePhone
    {
        return AttendancePhone::query()->create($extra + [
            'user_id' => $user->id, 'kind' => $kind, 'credential_hash' => bin2hex(random_bytes(16)), 'record' => '{}', 'label' => 'Test device',
        ]);
    }

    public function test_a_phone_is_set_up_only_from_a_phone_and_a_computer_only_from_a_computer(): void
    {
        $employee = $this->person();

        $this->actingAs($employee)->postJson('/api/attendance/phones/options', ['password' => self::PASSWORD], self::DESKTOP)
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson('/api/attendance/computers/options', ['password' => self::PASSWORD], self::ANDROID)
            ->assertUnprocessable()->assertJsonValidationErrors('computer');
        $this->postJson('/api/attendance/phones/options', ['password' => self::PASSWORD], self::ANDROID)->assertOk();
        $this->postJson('/api/attendance/computers/options', ['password' => self::PASSWORD], self::DESKTOP)->assertOk();
    }

    public function test_the_password_is_asked_again_before_either_device_is_added(): void
    {
        $employee = $this->person();

        $this->actingAs($employee)->postJson('/api/attendance/phones/options', ['password' => 'wrong'], self::ANDROID)->assertJsonValidationErrors('password');
        $this->postJson('/api/attendance/computers/options', ['password' => 'wrong'], self::DESKTOP)->assertJsonValidationErrors('password');
    }

    public function test_only_a_few_new_devices_may_be_set_up_a_day_even_if_they_were_switched_off(): void
    {
        $employee = $this->person();
        foreach (range(1, 3) as $i) {
            $this->device($employee, 'computer', ['revoked_at' => now(), 'revoke_reason' => 'Replaced by a newer set-up']);
        }

        $this->actingAs($employee)->postJson('/api/attendance/computers/options', ['password' => self::PASSWORD], self::DESKTOP)
            ->assertUnprocessable()->assertJsonValidationErrors('computer');
        // The phone has its own count.
        $this->postJson('/api/attendance/phones/options', ['password' => self::PASSWORD], self::ANDROID)->assertOk();
    }

    public function test_devices_set_up_more_than_a_day_ago_do_not_count(): void
    {
        $employee = $this->person();
        foreach (range(1, 3) as $i) {
            $this->device($employee, 'computer', ['revoked_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);
        }

        $this->actingAs($employee)->postJson('/api/attendance/computers/options', ['password' => self::PASSWORD], self::DESKTOP)->assertOk();
    }

    public function test_nobody_can_approve_their_own_device_but_another_administrator_can(): void
    {
        $admin = $this->person(Role::Admin);
        $own = $this->device($admin, 'computer');

        $this->actingAs($admin)->postJson("/api/admin/attendance/access/phones/{$own->id}/approve")->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertNull($own->fresh()->approved_at);

        $other = $this->person(Role::Admin);
        $this->actingAs($other)->postJson("/api/admin/attendance/access/phones/{$own->id}/approve")->assertOk();
        $this->assertNotNull($own->fresh()->approved_at);
    }

    public function test_a_work_computer_cannot_be_verified_from_a_phone(): void
    {
        $employee = $this->person();

        $this->actingAs($employee)->postJson('/api/attendance/computer/verify', ['challenge_id' => 1, 'credential' => ['x' => 1]], self::ANDROID)
            ->assertUnprocessable()->assertJsonValidationErrors('computer');
    }
}
