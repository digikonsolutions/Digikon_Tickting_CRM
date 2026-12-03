<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The phones people confirm attendance with. Only a public key is kept: never anything biometric.
        Schema::create('attendance_phones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('credential_hash', 64)->unique();
            $table->text('record'); // the stored public credential, as the library writes it
            $table->string('label', 120);
            $table->boolean('backup_eligible')->default(false);
            $table->boolean('backed_up')->default(false); // the passkey is synced to the person's account
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 300)->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });

        // One-time challenges: for one person and one purpose, usable once, short-lived.
        Schema::create('attendance_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 10); // register | punch
            $table->string('action', 20)->nullable();
            $table->string('challenge', 64);
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
        });

        // Someone without a suitable phone: accepted without the check, and shown for review.
        Schema::create('attendance_phone_exemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 300);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('ends_on')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'ended_at']);
        });

        Schema::table('attendance_policy_groups', function (Blueprint $table) {
            $table->string('phone_mode', 10)->default('off');
            $table->dateTime('phone_staged_since')->nullable();
        });

        Schema::table('attendance_events', function (Blueprint $table) {
            $table->string('verification', 12)->nullable(); // verified | unverified | exempt; null when not checked
            $table->foreignId('phone_id')->nullable()->constrained('attendance_phones')->nullOnDelete();
            $table->string('attachment', 20)->nullable(); // how the browser says it was confirmed
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('phone_id');
            $table->dropColumn(['verification', 'attachment']);
        });
        Schema::table('attendance_policy_groups', fn (Blueprint $table) => $table->dropColumn(['phone_mode', 'phone_staged_since']));
        Schema::dropIfExists('attendance_phone_exemptions');
        Schema::dropIfExists('attendance_challenges');
        Schema::dropIfExists('attendance_phones');
    }
};
