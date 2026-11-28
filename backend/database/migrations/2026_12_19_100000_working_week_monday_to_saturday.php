<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The working week is Monday to Saturday (Sunday off), 10:00 to 17:00 with 6 working hours a day, 36 a week.
 * Applies it to settings already saved. The old working days are remembered with the date they changed, so earlier
 * Saturdays do not turn into absences. Employees with their own shift keep it.
 */
return new class extends Migration
{
    private const WORKDAYS = [1, 2, 3, 4, 5, 6];

    public function up(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->json('previous_workdays')->nullable();
            $table->date('workdays_since')->nullable();
        });

        foreach (DB::table('attendance_settings')->get() as $row) {
            $old = array_map('intval', (array) json_decode((string) $row->workdays, true));
            $changed = $old !== self::WORKDAYS;
            $timezone = $row->timezone ?: config('attendance.defaults.timezone');
            DB::table('attendance_settings')->where('id', $row->id)->update([
                'workdays' => json_encode(self::WORKDAYS), 'start_time' => '10:00', 'end_time' => '17:00', 'expected_minutes' => 360, 'half_day_minutes' => 180,
                'previous_workdays' => $changed ? json_encode($old) : null,
                'workdays_since' => $changed ? CarbonImmutable::now($timezone)->toDateString() : null,
            ]);
        }

        if (! Schema::hasTable('support_settings')) {
            return;
        }
        // Support deadlines follow the same days and hours. Targets someone has tuned by hand are left alone.
        if (DB::table('support_settings')->where('key', 'hours')->exists()) {
            DB::table('support_settings')->where('key', 'hours')->update(['value' => json_encode(['days' => self::WORKDAYS, 'start' => '10:00', 'end' => '17:00']), 'updated_at' => now()]);
        }
        $sla = fn (int $day): array => [
            'urgent' => ['response' => 60, 'resolution' => 240],
            'high' => ['response' => 240, 'resolution' => $day],
            'normal' => ['response' => $day, 'resolution' => 3 * $day],
            'low' => ['response' => 2 * $day, 'resolution' => 5 * $day],
        ];
        $saved = DB::table('support_settings')->where('key', 'sla')->value('value');
        if ($saved !== null && json_decode((string) $saved, true) == $sla(9 * 60)) {
            DB::table('support_settings')->where('key', 'sla')->update(['value' => json_encode($sla(7 * 60)), 'updated_at' => now()]);
        }
        Illuminate\Support\Facades\Cache::forget('support.settings');
    }

    public function down(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->dropColumn(['previous_workdays', 'workdays_since']);
        });
    }
};
