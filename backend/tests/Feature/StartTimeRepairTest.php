<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The migration that stops MariaDB overwriting start times also gives overwritten breaks their start back. */
class StartTimeRepairTest extends TestCase
{
    use RefreshDatabase;

    public function test_overwritten_break_starts_are_restored_and_the_day_recounted_without_touching_lateness(): void
    {
        $user = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $day = fn (string $date) => AttendanceRecord::create([
            'user_id' => $user->id, 'work_date' => $date, 'check_in_at' => "{$date} 07:00:00", 'check_out_at' => "{$date} 10:00:00",
            'status' => 'late', 'is_late' => true, 'late_minutes' => 204, 'span_minutes' => 180, 'break_minutes' => 0, 'worked_minutes' => 180,
        ]);
        $break = fn (int $record, string $start, string $end, string $created) => DB::table('attendance_breaks')->insertGetId([
            'attendance_record_id' => $record, 'started_at' => $start, 'ended_at' => $end, 'source' => 'self', 'created_at' => $created, 'updated_at' => $end,
        ]);
        $first = $day('2026-11-26');
        $second = $day('2026-11-27');
        // Overwritten on a database five hours ahead; overwritten on one running on the app's clock; and an honest one.
        $ahead = $break($first->id, '2026-11-26 13:30:00', '2026-11-26 08:30:00', '2026-11-26 08:00:00');
        $same = $break($second->id, '2026-11-27 08:20:00', '2026-11-27 08:20:00', '2026-11-27 08:00:00');
        $honest = $break($second->id, '2026-11-27 09:00:00', '2026-11-27 09:10:00', '2026-11-27 09:00:00');

        (require database_path('migrations/2026_12_22_100000_stop_start_times_resetting_on_update.php'))->up();

        $start = fn (int $id) => substr((string) DB::table('attendance_breaks')->where('id', $id)->value('started_at'), 0, 19);
        $this->assertSame(['2026-11-26 08:00:00', '2026-11-27 08:00:00', '2026-11-27 09:00:00'], [$start($ahead), $start($same), $start($honest)]);
        // 150 minutes is under the half-day line (180), which the missing break had hidden. Lateness is not re-judged.
        $this->assertSame([30, 150, 204, 'half_day'], [$first->fresh()->break_minutes, $first->fresh()->worked_minutes, $first->fresh()->late_minutes, $first->fresh()->status]);
        $this->assertSame([30, 150], [$second->fresh()->break_minutes, $second->fresh()->worked_minutes]);
    }
}
