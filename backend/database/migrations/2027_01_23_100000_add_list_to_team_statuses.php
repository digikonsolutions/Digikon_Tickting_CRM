<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A step can belong to one list (a campaign's own "Creative review") instead of the whole department. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_statuses', function (Blueprint $table): void {
            $table->foreignId('team_list_id')->nullable()->after('team_space_id')->constrained('team_lists')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('team_statuses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_list_id');
        });
    }
};
