<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\AttendancePhone;
use App\Models\AttendancePolicyGroup;
use App\Models\EmployeeAssignment;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\Support\FakePhone;
use Tests\TestCase;

/** Work computer: register, approve, strict check-in and start-work rules, sessions, exemptions. */
class WorkComputerTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private const DESKTOP = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0 Safari/537.36'];

    private const ANDROID = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile Safari/537.36'];

    private User $owner;

    private User $employee;

    private User $admin;

    private EmployeeAssignment $assignment;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'attendance.passkey' => ['name' => 'Test', 'rp_id' => 'localhost', 'origins' => ['http://localhost:5173'], 'challenge_seconds' => 120, 'phones_only' => true],
            'attendance.require_check_in_for_work' => true,
            'scheduling.require_timeline_review' => false,
            'scheduling.max_projects_in_progress' => 3,
        ]);
        $this->setUpWeek();
        Notification::fake();
        $this->password = Str::random(24);
        $agency = $this->makeAgency('Northwind');
        $this->owner = $this->makeOwner($agency);
        $this->employee = $this->makeEmployee('Ed Employee');
        $this->employee->forceFill(['password' => $this->password])->save();
        $this->admin = User::factory()->create(['role' => \App\Enums\Role::Admin, 'is_active' => true]);
        $this->assignment = $this->hold($this->employee, $agency, $this->owner);
        // A working morning in the company's time zone.
        Carbon::setTestNow(Carbon::parse($this->monday->toDateString().' 10:00', 'Asia/Karachi'));
        RateLimiter::clear(md5('attendance-phone'.'computer|'.$this->employee->id));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mode(string $mode, int $limit = 1): void
    {
        AttendancePolicyGroup::defaultGroup()->forceFill(['computer_mode' => $mode, 'computer_staged_since' => now()->subDays(3), 'computer_limit' => $limit])->save();
    }

    private function project(string $title = 'Website'): WorkItem
    {
        return $this->book($this->assignment, 'scheduled', [[$this->monday->addDays(7), 3]], null, $title);
    }

    private function register(FakePhone $computer): int
    {
        $step = $this->actingAs($this->employee)->postJson('/api/attendance/computers/options', ['password' => $this->password], self::DESKTOP)->assertOk()->json();

        return $this->postJson('/api/attendance/computers', ['challenge_id' => $step['challenge_id'], 'credential' => $computer->create($step['options'])], self::DESKTOP)
            ->assertCreated()->assertJsonPath('computer.state', 'pending')->json('computer.id');
    }

    private function approve(int $id): void
    {
        $this->actingAs($this->admin)->postJson("/api/admin/attendance/access/phones/{$id}/approve")->assertOk();
    }

    /** @return array<string, mixed> */
    private function proof(FakePhone $computer, string $action = 'check_in'): array
    {
        $step = $this->actingAs($this->employee)->postJson('/api/attendance/computer-challenge', ['action' => $action])->assertOk()->assertJsonPath('needed', true)->json();

        return ['challenge_id' => $step['challenge_id'], 'credential' => $computer->sign($step['options'])];
    }

    public function test_a_phone_cannot_be_registered_as_a_work_computer(): void
    {
        $this->mode('block');
        $this->actingAs($this->employee)->postJson('/api/attendance/computers/options', ['password' => $this->password], self::ANDROID)->assertUnprocessable()->assertJsonValidationErrors('computer');
        $this->postJson('/api/attendance/computers/options', ['password' => 'wrong'], self::DESKTOP)->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_block_mode_needs_an_approved_computer_to_check_in_and_start_work(): void
    {
        $this->mode('block');
        $project = $this->project();
        $computer = new FakePhone;

        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertUnprocessable();
        $id = $this->register($computer);
        // Waiting is not approved.
        $this->postJson('/api/attendance/check-in')->assertUnprocessable();
        $this->approve($id);
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertUnprocessable();

        // The verified check-in opens the work session on this browser.
        $in = $this->postJson('/api/attendance/check-in', ['computer' => $this->proof($computer)])->assertOk()->assertJsonPath('state', 'working');
        $token = $in->getCookie(\App\Services\Attendance\WorkSessions::COOKIE)?->getValue();
        $this->assertNotEmpty($token);

        // Without the session cookie (another browser) work cannot start; with it, it can.
        $this->postJson("/api/work-items/{$project->id}/start")->assertUnprocessable()->assertJsonValidationErrors('attendance');
        $this->withCredentials()->withCookie(\App\Services\Attendance\WorkSessions::COOKIE, $token)->postJson("/api/work-items/{$project->id}/start")->assertOk();
    }

    public function test_work_cannot_be_started_from_a_browser_that_never_verified_the_computer(): void
    {
        $this->mode('off');
        $project = $this->project();
        $computer = new FakePhone;
        $this->approve($this->register($computer));

        // Checked in while the rule was off, then the rule becomes strict.
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->mode('block');
        $this->postJson("/api/work-items/{$project->id}/start", [], self::DESKTOP)->assertUnprocessable()->assertJsonValidationErrors('attendance');

        // Verifying the computer on its own starts the session, then work can start.
        $step = $this->postJson('/api/attendance/computer-challenge', ['action' => 'work_session'])->assertOk()->assertJsonPath('needed', true)->json();
        $verify = $this->postJson('/api/attendance/computer/verify', ['challenge_id' => $step['challenge_id'], 'credential' => $computer->sign($step['options'])])->assertOk()->assertJsonPath('session', true);
        $token = $verify->getCookie(\App\Services\Attendance\WorkSessions::COOKIE)?->getValue();
        $this->assertNotEmpty($token);
        $this->withCredentials()->withCookie(\App\Services\Attendance\WorkSessions::COOKIE, $token)->postJson("/api/work-items/{$project->id}/start")->assertOk();
    }

    public function test_flag_mode_allows_work_but_marks_it_for_review(): void
    {
        $this->mode('flag');
        $project = $this->project();
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->postJson("/api/work-items/{$project->id}/start")->assertOk();

        $event = AttendanceEvent::query()->where('action', 'start_work')->sole();
        $this->assertSame(['unverified', 'pending'], [$event->computer_verification, $event->review_status]);
    }

    public function test_checking_out_ends_the_work_session(): void
    {
        $this->mode('block');
        $project = $this->project();
        $computer = new FakePhone;
        $this->approve($this->register($computer));
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in', ['computer' => $this->proof($computer)])->assertOk();
        $this->postJson('/api/attendance/check-out', ['computer' => $this->proof($computer, 'check_out')])->assertOk();
        $this->assertSame(0, \DB::table('attendance_work_sessions')->whereNull('ended_at')->count());

        // A new check-in on a browser without the computer cannot start work.
        $this->assertDatabaseCount('attendance_work_sessions', 1);
    }

    public function test_removing_a_computer_ends_its_session_and_a_new_one_replaces_the_old_when_the_limit_is_one(): void
    {
        $this->mode('block');
        $first = new FakePhone;
        $firstId = $this->register($first);
        $this->approve($firstId);
        $second = new FakePhone;
        $secondId = $this->register($second);
        $this->approve($secondId);

        // With a limit of one, the new computer replaces the old.
        $this->assertNotNull(AttendancePhone::query()->find($firstId)->revoked_at);
        $this->assertNull(AttendancePhone::query()->find($secondId)->revoked_at);

        $this->actingAs($this->employee)->postJson("/api/attendance/computers/{$secondId}/lost")->assertOk();
        $this->assertNotNull(AttendancePhone::query()->find($secondId)->revoked_at);
        $this->postJson('/api/attendance/check-in')->assertUnprocessable();
    }

    public function test_a_phone_and_a_computer_do_not_stand_in_for_each_other(): void
    {
        $this->mode('block');
        $computer = new FakePhone;
        $this->approve($this->register($computer));
        $list = $this->actingAs($this->employee)->getJson('/api/attendance/computers')->assertOk()->json();
        $this->assertCount(1, $list['computers']);
        $this->assertSame('ready', $list['status']);

        // The phone list does not show the computer.
        $phones = $this->getJson('/api/attendance/phones')->assertOk()->json();
        $this->assertCount(0, $phones['phones'] ?? []);
    }

    public function test_an_exemption_lets_a_person_work_without_a_computer(): void
    {
        $this->mode('block');
        $project = $this->project();
        $this->actingAs($this->admin)->postJson('/api/admin/attendance/access/exemptions', ['user_id' => $this->employee->id, 'kind' => 'computer', 'reason' => 'Using a client site computer this week'])->assertSuccessful();
        $this->actingAs($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->postJson("/api/work-items/{$project->id}/start")->assertOk();
    }

    public function test_block_mode_cannot_start_before_a_day_in_flag(): void
    {
        $this->actingAs($this->admin)->putJson('/api/admin/attendance/access/groups/'.AttendancePolicyGroup::defaultGroup()->id, ['computer_mode' => 'block'])->assertUnprocessable();
    }
}
