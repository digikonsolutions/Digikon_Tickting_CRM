<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->string('repeat_every', 12)->nullable()->index();
            // The day of the month a monthly series aims for, so a short month does not move it for good.
            $table->unsignedTinyInteger('repeat_day')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->dropIndex(['repeat_every']);
            $table->dropColumn(['repeat_every', 'repeat_day']);
        });
    }
};
