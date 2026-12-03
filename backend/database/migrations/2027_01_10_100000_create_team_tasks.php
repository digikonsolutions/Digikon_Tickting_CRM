<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Team tasks: the internal team's own work, kept apart from agency projects and tickets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_spaces', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('description', 500)->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('team_space_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('is_lead')->default(false);
            $table->timestamps();
            $table->unique(['team_space_id', 'user_id']);
        });

        Schema::create('team_lists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 120);
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('team_kinds', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40)->unique();
            $table->timestamps();
        });

        Schema::create('team_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_list_id')->constrained('team_lists')->cascadeOnDelete();
            // One level only: a subtask never has subtasks of its own.
            $table->foreignId('parent_id')->nullable()->constrained('team_tasks')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->foreignId('team_kind_id')->nullable()->constrained('team_kinds')->nullOnDelete();
            $table->string('status', 20)->default('todo');
            $table->string('priority', 10)->default('normal');
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('estimate_hours', 7, 2)->nullable();
            $table->string('blocked_reason', 500)->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['team_list_id', 'status']);
        });

        Schema::create('team_task_assignees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['team_task_id', 'user_id']);
        });

        Schema::create('team_task_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // The agreed starting set; the admin can rename, remove or add to both.
        $now = now();
        DB::table('team_spaces')->insert(array_map(fn (string $name): array => ['name' => $name, 'created_at' => $now, 'updated_at' => $now], ['Web', 'Ads', 'Company']));
        DB::table('team_kinds')->insert(array_map(fn (string $name): array => ['name' => $name, 'created_at' => $now, 'updated_at' => $now], ['Web', 'Ads', 'Design', 'Content', 'Operations', 'Other']));
    }

    public function down(): void
    {
        foreach (['team_task_events', 'team_task_assignees', 'team_tasks', 'team_kinds', 'team_lists', 'team_space_members', 'team_spaces'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
