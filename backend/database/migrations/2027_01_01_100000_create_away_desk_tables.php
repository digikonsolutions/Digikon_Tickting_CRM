<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The away desk: when an agency owner is away, a rules-only assistant takes their clients' messages.
        Schema::create('desk_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->boolean('away_now')->default(false);
            $table->json('work_days'); // ISO days, 1 = Monday
            $table->string('work_start', 5);
            $table->string('work_end', 5);
            $table->string('timezone', 64);
            $table->boolean('email_urgent')->default(false);
            $table->timestamps();
        });

        // One conversation per client of an agency.
        Schema::create('desk_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('needs_owner')->default(false);
            $table->boolean('urgent')->default(false);
            $table->boolean('awaiting_details')->default(false);
            $table->timestamp('bot_quiet_until')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('last_alert_at')->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'client_id']);
            $table->index(['agency_id', 'needs_owner']);
        });

        Schema::create('desk_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desk_thread_id')->constrained()->cascadeOnDelete();
            $table->string('sender', 10); // client | bot | owner
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20)->nullable(); // what a bot reply was: answer, urgent, request ...
            $table->text('body');
            $table->json('extra')->nullable(); // an answer's blocks, or questions offered
            $table->timestamps();
            $table->index(['desk_thread_id', 'id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desk_messages');
        Schema::dropIfExists('desk_threads');
        Schema::dropIfExists('desk_settings');
    }
};
