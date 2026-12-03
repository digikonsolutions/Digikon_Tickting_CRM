<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Team tasks, Stage D: tags, checklists and comments. Files use the polymorphic attachments table. */
return new class extends Migration
{
    public function up(): void
    {
        // A tag belongs to one space, so the words one space uses are never offered in another.
        Schema::create('team_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 30);
            $table->timestamps();
            $table->unique(['team_space_id', 'name']);
        });

        Schema::create('team_task_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->foreignId('team_tag_id')->constrained('team_tags')->cascadeOnDelete();
            $table->unique(['team_task_id', 'team_tag_id']);
        });

        Schema::create('team_checklist_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->string('title', 160);
            $table->boolean('is_done')->default(false);
            $table->timestamps();
        });

        Schema::create('team_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['team_comments', 'team_checklist_items', 'team_task_tags', 'team_tags'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
