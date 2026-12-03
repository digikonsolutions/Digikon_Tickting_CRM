<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceSetting;
use App\Models\User;
use App\Services\Support\SlaCalculator;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The company's week: Monday to Saturday with Sunday off, 6 hours a day and 36 a week, from 10:00 to 17:00. */
class WorkingWeekTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-01 08:00', 'Asia/Karachi'));
        $this->employee = User::factory()->create(['role' => Role::Employee]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Karachi'));
    }

    private function me()
    {
        return $this->actingAs(User::query()->findOrFail($this->employee->id));
    }

    public function test_the_default_rules_are_the_company_week_everywhere(): void
    {
        $setting = AttendanceSetting::current();
        $this->assertSame([1, 2, 3, 4, 5, 6], $setting->workdays);
        $this->assertSame(['10:00', '17:00', 360], [$setting->start_time, $setting->end_time, $setting->expected_minutes]);
        $this->assertSame([[1, 2, 3, 4, 5, 6], 6, 36], [config('scheduling.working_days'), config('scheduling.daily_capacity_hours'), config('scheduling.weekly_capacity_hours')]);
        $this->assertSame(['days' => [1, 2, 3, 4, 5, 6], 'start' => '10:00', 'end' => '17:00'], config('support.hours'));
        $this->assertSame(36, config('letters.defaults.weekly_hours'));

        // A full week is six days of six hours (for someone who had started by then).
        $this->employee->employeeProfile()->updateOrCreate([], ['join_date' => '2026-11-02']);
        $this->at('2026-11-16 08:00');
        $days = $this->me()->getJson('/api/attendance/days?from=2026-11-09&to=2026-11-15')->assertOk()->assertJsonPath('summary.expected_minutes', 36 * 60)->json('days');
        $this->assertSame('weekly_off', end($days)['status']);

        // A support deadline set on Saturday evening starts counting on Monday at 10:00.
        $due = SlaCalculator::fromConfig()->addBusinessMinutes(CarbonImmutable::parse('2026-11-14 18:00', 'Asia/Karachi'), 60);
        $this->assertSame('2026-11-16 11:00', $due->setTimezone('Asia/Karachi')->format('Y-m-d H:i'));
    }

    public function test_saturday_is_a_working_day_late_after_quarter_past_ten_and_sunday_is_off(): void
    {
        $this->at('2026-11-14 10:15'); // Saturday
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('record.is_late', false)->assertJsonPath('record.off_day_work', false);

        $this->at('2026-11-16 10:16'); // Monday
        $this->me()->postJson('/api/attendance/check-in')->assertOk()->assertJsonPath('record.is_late', true)->assertJsonPath('record.late_minutes', 16);

        $this->at('2026-11-22 12:00'); // Sunday
        $this->me()->getJson('/api/attendance/today')->assertOk()->assertJsonPath('day_kind', 'weekly_off');
    }

    public function test_changing_the_working_days_does_not_rewrite_earlier_days(): void
    {
        AttendanceSetting::current()->update(['workdays' => [1, 2, 3, 4, 5]]);
        $this->employee->employeeProfile()->updateOrCreate([], ['join_date' => '2026-11-02']);
        $this->at('2026-11-18 12:00'); // Wednesday: Saturdays become working days from today
        $form = AttendanceSetting::current()->only(['timezone', 'start_time', 'end_time', 'expected_minutes', 'grace_minutes', 'half_day_minutes', 'break_allowed_minutes', 'overtime_enabled', 'overtime_threshold_minutes', 'auto_close_hours', 'reminders_enabled', 'checkin_reminder_minutes', 'checkout_reminder_minutes', 'correction_window_days']);
        $this->actingAs($this->admin)->putJson('/api/admin/attendance/settings', ['workdays' => [1, 2, 3, 4, 5, 6]] + $form)->assertOk();

        $this->at('2026-11-23 12:00');
        $status = collect($this->me()->getJson('/api/attendance/days?from=2026-11-14&to=2026-11-21')->assertOk()->json('days'))->pluck('status', 'date');
        $this->assertSame('weekly_off', $status['2026-11-14']);
        $this->assertSame('absent', $status['2026-11-21']);
    }

    public function test_the_migration_updates_saved_settings(): void
    {
        $migration = require database_path('migrations/2026_12_19_100000_working_week_monday_to_saturday.php');
        $migration->down();
        DB::table('attendance_settings')->delete();
        DB::table('attendance_settings')->insert(['workdays' => '[1,2,3,4,5]', 'start_time' => '09:00', 'end_time' => '18:00', 'expected_minutes' => 480, 'half_day_minutes' => 240, 'timezone' => 'Asia/Karachi']);
        DB::table('support_settings')->updateOrInsert(['key' => 'hours'], ['value' => json_encode(['days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00']), 'created_at' => now(), 'updated_at' => now()]);

        $this->at('2026-11-28 15:00');
        $migration->up();

        $setting = AttendanceSetting::current()->fresh();
        $this->assertSame([[1, 2, 3, 4, 5, 6], '10:00', '17:00', 360, 180], [$setting->workdays, $setting->start_time, $setting->end_time, $setting->expected_minutes, $setting->half_day_minutes]);
        $this->assertSame([[1, 2, 3, 4, 5], '2026-11-28'], [$setting->previous_workdays, $setting->workdays_since->toDateString()]);
        $this->assertSame('10:00', json_decode(DB::table('support_settings')->where('key', 'hours')->value('value'), true)['start']);
    }
}
