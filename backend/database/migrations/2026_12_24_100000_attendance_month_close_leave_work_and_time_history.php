<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A closed month cannot change. The figures at closing time are kept, so an export never moves afterwards.
        Schema::create('attendance_month_closes', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->unique(); // YYYY-MM
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_at')->nullable(); // null while reopened
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reopened_at')->nullable();
            $table->string('reopen_reason', 500)->nullable();
            $table->json('rows')->nullable();
            $table->timestamps();
        });

        // "I am working on a day of my approved leave": waits for an administrator.
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->date('work_date_requested')->nullable();
            $table->string('work_request_note', 500)->nullable();
        });

        // What a ticket time entry said before it was changed or removed.
        Schema::create('time_entry_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('time_entry_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 10); // updated | deleted
            $table->date('entry_date');
            $table->json('before');
            $table->json('after')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'entry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('time_entry_changes');
        Schema::table('leave_requests', fn (Blueprint $table) => $table->dropColumn(['work_date_requested', 'work_request_note']));
        Schema::dropIfExists('attendance_month_closes');
    }
};
