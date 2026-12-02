<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A work computer is registered the way a phone is: a passkey that the computer's own unlock (Windows Hello, Touch ID,
        // or its PIN) protects. The same table holds both, told apart by "kind".
        Schema::table('attendance_phones', function (Blueprint $table) {
            $table->string('kind', 10)->default('phone')->after('user_id'); // phone | computer
            $table->index(['user_id', 'kind', 'revoked_at']);
        });
        Schema::table('attendance_phone_exemptions', function (Blueprint $table) {
            $table->string('kind', 10)->default('phone')->after('user_id');
        });

        // The work-computer rule of a policy group: off, flag (accept and mark for review) or block (refuse).
        Schema::table('attendance_policy_groups', function (Blueprint $table) {
            $table->string('computer_mode', 10)->default('off');
            $table->dateTime('computer_staged_since')->nullable();
            $table->unsignedTinyInteger('computer_limit')->default(1);
        });

        // Work can only be started from the computer that was verified at check-in: this is that proof, tied to one browser.
        Schema::create('attendance_work_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('computer_id')->constrained('attendance_phones')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('label', 120);
            $table->string('ip', 45)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('expires_at');
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'ended_at']);
        });

        Schema::table('attendance_events', function (Blueprint $table) {
            $table->string('computer_verification', 12)->nullable(); // verified | unverified | exempt; null when not checked
            $table->foreignId('computer_id')->nullable()->constrained('attendance_phones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('computer_id');
            $table->dropColumn('computer_verification');
        });
        Schema::dropIfExists('attendance_work_sessions');
        Schema::table('attendance_policy_groups', fn (Blueprint $table) => $table->dropColumn(['computer_mode', 'computer_staged_since', 'computer_limit']));
        Schema::table('attendance_phone_exemptions', fn (Blueprint $table) => $table->dropColumn('kind'));
        Schema::table('attendance_phones', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'kind', 'revoked_at']);
            $table->dropColumn('kind');
        });
    }
};
