<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The computed scorecard of one employee for one month, kept so a review can be compared with what was computed.
        Schema::create('employee_performance_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7); // YYYY-MM
            $table->json('parts');
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('confidence', 8); // none | low | medium | high
            $table->unsignedSmallInteger('points')->default(0);
            $table->timestamp('computed_at');
            $table->timestamps();
            $table->unique(['user_id', 'period']);
        });

        // The AI draft about the numbers, what the reviewer made of it, and where it ended up.
        Schema::create('employee_review_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->json('ai_draft')->nullable();
            $table->foreignId('ai_usage_id')->nullable()->constrained('ai_usages')->nullOnDelete();
            $table->json('edited')->nullable(); // strengths, concerns, suggestions, goals as the reviewer left them
            $table->string('status', 10)->default('draft'); // draft | reviewed | published
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('feedback_id')->nullable()->constrained('employee_feedback')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'period']);
        });

        // Bonus advice: the label comes from the written policy, the decision from a person.
        Schema::create('bonus_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->string('policy_version', 20);
            $table->string('label', 12); // eligible | review | not_eligible
            $table->json('reasons');
            $table->string('tier', 20)->nullable();
            $table->unsignedBigInteger('suggested_amount_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('decision', 10)->default('pending'); // pending | approved | declined
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_recommendations');
        Schema::dropIfExists('employee_review_drafts');
        Schema::dropIfExists('employee_performance_periods');
    }
};
