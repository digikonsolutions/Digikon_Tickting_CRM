<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One settings row: the organisation's default schedule and rules.
        Schema::create('attendance_settings', function (Blueprint $table) {
            $table->id();
            $table->string('timezone', 64)->nullable();
            $table->json('workdays');
            $table->string('start_time', 5)->default('09:00');
            $table->string('end_time', 5)->default('18:00');
            $table->unsignedSmallInteger('expected_minutes')->default(360);
            $table->unsignedSmallInteger('grace_minutes')->default(15);
            $table->unsignedSmallInteger('half_day_minutes')->default(180);
            $table->unsignedSmallInteger('break_allowed_minutes')->default(60);
            $table->boolean('overtime_enabled')->default(true);
            $table->unsignedSmallInteger('overtime_threshold_minutes')->default(30);
            $table->unsignedSmallInteger('auto_close_hours')->default(4);
            $table->boolean('reminders_enabled')->default(true);
            $table->unsignedSmallInteger('checkin_reminder_minutes')->default(15);
            $table->unsignedSmallInteger('checkout_reminder_minutes')->default(30);
            $table->unsignedSmallInteger('correction_window_days')->default(14);
            $table->timestamps();
        });

        // An employee's own shift. Any null column falls back to the organisation setting.
        Schema::create('attendance_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('timezone', 64)->nullable();
            $table->json('workdays')->nullable();
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->unsignedSmallInteger('expected_minutes')->nullable();
            $table->unsignedSmallInteger('grace_minutes')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name', 120);
            $table->timestamps();
        });

        // One record per employee per local day. Times are server clock instants.
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->string('status', 16)->default('present');
            $table->boolean('is_late')->default(false);
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->unsignedSmallInteger('span_minutes')->default(0);
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->unsignedSmallInteger('worked_minutes')->default(0);
            $table->unsignedSmallInteger('overtime_minutes')->default(0);
            $table->unsignedSmallInteger('expected_minutes')->default(0);
            $table->boolean('auto_closed')->default(false);
            $table->boolean('adjusted')->default(false);
            $table->boolean('off_day_work')->default(false);
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'work_date']);
            $table->index(['work_date', 'status']);
        });

        Schema::create('attendance_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_record_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('source', 12)->default('self');
            $table->timestamps();
            $table->index('attendance_record_id');
        });

        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->string('kind', 20);
            $table->timestamp('requested_check_in')->nullable();
            $table->timestamp('requested_check_out')->nullable();
            $table->text('reason');
            $table->string('status', 12)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'work_date']);
        });

        // Every admin edit and applied correction, with what it replaced.
        Schema::create('attendance_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('work_date');
            $table->string('action', 24);
            $table->string('reason', 500)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'work_date']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('half_day')->default(false);
            $table->decimal('days', 5, 1);
            $table->text('reason');
            $table->string('status', 12)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'start_date']);
        });

        Schema::create('leave_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('type', 16);
            $table->decimal('days', 5, 1);
            $table->timestamps();
            $table->unique(['user_id', 'year', 'type']);
        });
    }

    public function down(): void
    {
        foreach (['leave_allowances', 'leave_requests', 'attendance_audits', 'attendance_corrections', 'attendance_breaks', 'attendance_records', 'attendance_holidays', 'attendance_schedules', 'attendance_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
