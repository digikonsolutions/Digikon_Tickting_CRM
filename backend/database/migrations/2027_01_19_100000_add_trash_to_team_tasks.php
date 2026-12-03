<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A deleted task waits in a trash for a while, so a lead can bring it back. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->foreignId('deleted_by_id')->nullable()->after('created_by_id')->constrained('users')->nullOnDelete();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('deleted_by_id');
            $table->dropSoftDeletes();
        });
    }
};
