<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The owner's own switch for the AI helpers. On by default: where the platform has AI switched on for an agency
        // (config/ai.php), nothing changes until its owner turns it off.
        Schema::table('agencies', function (Blueprint $table) {
            $table->boolean('ai_helper_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn('ai_helper_enabled');
        });
    }
};
