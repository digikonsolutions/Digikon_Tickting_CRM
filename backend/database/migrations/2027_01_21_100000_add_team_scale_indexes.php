<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lookups the Team area makes by person and by due date, so they stay fast at 1000 people and 50 departments. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_task_assignees', function (Blueprint $table): void {
            $table->index(['user_id', 'team_task_id'], 'team_assignees_user_task');
        });
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->index(['team_list_id', 'due_date'], 'team_tasks_list_due');
        });
    }

    public function down(): void
    {
        Schema::table('team_task_assignees', fn (Blueprint $table) => $table->dropIndex('team_assignees_user_task'));
        Schema::table('team_tasks', fn (Blueprint $table) => $table->dropIndex('team_tasks_list_due'));
    }
};
