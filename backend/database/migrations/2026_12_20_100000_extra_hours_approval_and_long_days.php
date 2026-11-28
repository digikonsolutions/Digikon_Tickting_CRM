<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Overtime and work on a day off now wait for an administrator's approval. A forgotten day also stays open longer, until
 * shortly before the next shift, so a long day of real work is not closed with nothing counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->string('extra_status', 12)->default('none'); // none | pending | approved | rejected
            $table->foreignId('extra_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('extra_reviewed_at')->nullable();
            $table->string('extra_note', 500)->nullable();
            $table->index(['extra_status', 'work_date']);
        });

        // Work on a day off is its own kind of extra time, not overtime as well.
        DB::table('attendance_records')->where('off_day_work', true)->update(['overtime_minutes' => 0]);
        DB::table('attendance_records')->whereNotNull('check_out_at')->where('auto_closed', false)
            ->where(fn ($q) => $q->where('overtime_minutes', '>', 0)->orWhere(fn ($d) => $d->where('off_day_work', true)->where('worked_minutes', '>', 0)))
            ->update(['extra_status' => 'pending']);
        DB::table('attendance_settings')->where('auto_close_hours', 4)->update(['auto_close_hours' => 16]);
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex(['extra_status', 'work_date']);
            $table->dropConstrainedForeignId('extra_reviewed_by');
            $table->dropColumn(['extra_status', 'extra_reviewed_at', 'extra_note']);
        });
    }
};
