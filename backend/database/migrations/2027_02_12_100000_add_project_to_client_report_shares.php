<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Shared links can now also be one project's report: the month is then empty and the project is set. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_report_shares', function (Blueprint $table): void {
            $table->foreignId('work_item_id')->nullable()->after('client_id')->constrained('work_items')->cascadeOnDelete();
            $table->string('month', 7)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('client_report_shares', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('work_item_id');
        });
    }
};
