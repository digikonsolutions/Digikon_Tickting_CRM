<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A sprint is a time box of a department; a goal is something the department is working towards.
        Schema::create('team_sprints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('goal', 500)->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 12)->default('planned');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['team_space_id', 'status']);
        });

        Schema::create('team_goals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_date')->nullable();
            $table->string('status', 12)->default('active');
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['team_space_id', 'status']);
        });

        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->foreignId('team_sprint_id')->nullable()->after('team_list_id')->constrained('team_sprints')->nullOnDelete();
            $table->foreignId('team_goal_id')->nullable()->after('team_sprint_id')->constrained('team_goals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_goal_id');
            $table->dropConstrainedForeignId('team_sprint_id');
        });
        Schema::dropIfExists('team_goals');
        Schema::dropIfExists('team_sprints');
    }
};
