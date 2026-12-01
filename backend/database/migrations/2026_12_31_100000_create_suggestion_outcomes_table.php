<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What an agency was offered while writing a ticket, and what it then did: the measure of how good the
        // suggestions and drafts are. No ticket text is kept here.
        Schema::create('suggestion_outcomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained()->cascadeOnDelete();
            // The first project offered, and whether the ticket was made in it.
            $table->foreignId('suggested_work_item_id')->nullable()->constrained('work_items')->nullOnDelete();
            $table->boolean('project_accepted')->nullable();
            // The draft that was used, and which of its parts were changed before the ticket was made.
            $table->foreignId('ai_usage_id')->nullable()->constrained('ai_usages')->nullOnDelete();
            $table->json('draft_changes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['agency_id', 'decided_at']);
            $table->index(['user_id', 'ticket_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suggestion_outcomes');
    }
};
