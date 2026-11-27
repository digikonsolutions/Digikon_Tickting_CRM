<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A policy group decides which punch controls apply to its members (Office, Remote, ...).
        Schema::create('attendance_policy_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('network_mode', 8)->default('off'); // off | flag | reason | block
            $table->string('device_mode', 8)->default('off');
            $table->unsignedTinyInteger('device_limit')->default(2);
            $table->boolean('require_day_note')->default(false);
            $table->json('checked_actions')->nullable(); // which punches are checked; null = check-in and check-out
            $table->boolean('is_default')->default(false);
            $table->timestamp('staged_since')->nullable(); // when a mode first left "off": "block" needs a day of "flag" first
            $table->timestamps();
        });

        Schema::create('attendance_networks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('attendance_policy_groups')->cascadeOnDelete();
            $table->string('label', 80);
            $table->string('cidr', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('group_id');
        });

        // A browser an employee punches from. Only a hash of the cookie token is stored; no fingerprinting.
        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('label', 120);
            $table->timestamp('approved_at')->nullable(); // null = waiting for approval
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });

        // One row per punch attempt, with where it came from and what the access rules made of it.
        Schema::create('attendance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('attendance_policy_groups')->nullOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('attendance_devices')->nullOnDelete();
            $table->string('action', 16);
            $table->string('outcome', 10)->default('accepted'); // accepted | blocked
            $table->string('ip', 45)->nullable();
            $table->string('network_status', 12)->default('exempt'); // inside | outside | unknown | exempt
            $table->string('device_status', 12)->default('exempt'); // known | new | unregistered | revoked | exempt
            $table->string('reason', 500)->nullable();
            $table->string('day_note', 500)->nullable();
            $table->string('review_status', 10)->default('none'); // none | pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['review_status', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['group_id', 'created_at']);
        });

        Schema::create('attendance_access_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('summary', 300);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('attendance_schedules', function (Blueprint $table) {
            $table->foreignId('policy_group_id')->nullable()->constrained('attendance_policy_groups')->nullOnDelete();
        });

        // The kill switch: when false, no access rule is enforced anywhere.
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->boolean('access_enabled')->default(true);
        });

        DB::table('attendance_policy_groups')->insert([
            'name' => 'Everyone', 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('attendance_settings', fn (Blueprint $table) => $table->dropColumn('access_enabled'));
        Schema::table('attendance_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('policy_group_id');
        });
        foreach (['attendance_access_audits', 'attendance_events', 'attendance_devices', 'attendance_networks', 'attendance_policy_groups'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
