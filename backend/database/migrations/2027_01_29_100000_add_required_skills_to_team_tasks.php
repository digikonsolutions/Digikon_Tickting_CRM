<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The skills a task needs, so whoever assigns it can be told who does not list them.
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->json('required_skills')->nullable()->after('acceptance_criteria');
        });
    }

    public function down(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->dropColumn('required_skills');
        });
    }
};
