<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many AI uses a day an agency's plan includes. Empty means the general limit in config/ai.php.
        Schema::table('agencies', function (Blueprint $table) {
            $table->unsignedSmallInteger('ai_daily_limit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn('ai_daily_limit');
        });
    }
};
