<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the person is on this task: "Frontend developer", "Designer", "QA tester".
        Schema::table('team_task_assignees', function (Blueprint $table): void {
            $table->string('role', 60)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('team_task_assignees', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }
};
