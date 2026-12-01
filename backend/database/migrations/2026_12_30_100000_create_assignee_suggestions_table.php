<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who was suggested for a support ticket, and who got it: the measure of how good the suggestions are.
        Schema::create('assignee_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('suggested_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('chosen_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('accepted')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['ticket_id', 'decided_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assignee_suggestions');
    }
};
