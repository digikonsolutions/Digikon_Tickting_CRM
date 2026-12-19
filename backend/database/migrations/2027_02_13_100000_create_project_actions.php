<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What an owner applied from a project's "Next action": a plain log, one row per click, so nothing is sent twice in a day. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_item_id')->constrained('work_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40);
            $table->json('payload')->nullable();
            $table->dateTime('created_at');
            $table->index(['work_item_id', 'type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_actions');
    }
};
