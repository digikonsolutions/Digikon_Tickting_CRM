<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per agency per day with its key numbers, so the dashboard brief and reports can compare with last week and
 * forecast. Written by `agencies:snapshot` each night, and for today whenever the owner opens the brief.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_daily_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->json('metrics');
            $table->timestamps();
            $table->unique(['agency_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_daily_snapshots');
    }
};
