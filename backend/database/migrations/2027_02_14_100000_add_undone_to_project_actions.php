<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An owner can take back an applied action shortly after: the row stays in the log, marked as undone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_actions', function (Blueprint $table): void {
            $table->dateTime('undone_at')->nullable()->after('payload');
        });
    }

    public function down(): void
    {
        Schema::table('project_actions', function (Blueprint $table): void {
            $table->dropColumn('undone_at');
        });
    }
};