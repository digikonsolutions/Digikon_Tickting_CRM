<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Timers also run on support tickets that have no project (work done by the shared team). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('work_item_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left nullable: entries without a project cannot be given one.
    }
};
