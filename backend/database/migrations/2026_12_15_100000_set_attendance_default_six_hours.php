<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The expected working day is 6 hours (360 min), matching the scheduling capacity. Databases created while the default was
// still 7 or 8 hours get the new default; a value an admin chose on purpose (anything else) is left alone.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('attendance_settings')->whereIn('expected_minutes', [420, 450, 480])->update(['expected_minutes' => 360]);
        DB::table('attendance_settings')->where('half_day_minutes', '>', 180)->whereIn('half_day_minutes', [210, 225, 240])->update(['half_day_minutes' => 180]);
        DB::table('attendance_schedules')->whereIn('expected_minutes', [420, 450, 480])->update(['expected_minutes' => 360]);
    }

    public function down(): void
    {
    }
};
