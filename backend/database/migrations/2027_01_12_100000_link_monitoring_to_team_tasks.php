<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which team task a browser record or snapshot was taken on. Deliberately no foreign key: the mark is what keeps a
        // record from every agency, so removing a task must never clear it.
        Schema::table('browser_history_events', function (Blueprint $table) {
            $table->unsignedBigInteger('team_task_id')->nullable()->after('work_item_id');
            $table->index(['team_task_id', 'occurred_at']);
        });
        Schema::table('work_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('team_task_id')->nullable()->after('work_item_id');
            $table->index(['team_task_id', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::table('browser_history_events', function (Blueprint $table) {
            $table->dropIndex(['team_task_id', 'occurred_at']);
            $table->dropColumn('team_task_id');
        });
        Schema::table('work_snapshots', function (Blueprint $table) {
            $table->dropIndex(['team_task_id', 'captured_at']);
            $table->dropColumn('team_task_id');
        });
    }
};
