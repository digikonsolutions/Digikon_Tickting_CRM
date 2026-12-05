<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who checks a task before it counts as done, and what "done" means for it.
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->foreignId('reviewer_id')->nullable()->after('created_by_id')->constrained('users')->nullOnDelete();
            $table->text('acceptance_criteria')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reviewer_id');
            $table->dropColumn('acceptance_criteria');
        });
    }
};
