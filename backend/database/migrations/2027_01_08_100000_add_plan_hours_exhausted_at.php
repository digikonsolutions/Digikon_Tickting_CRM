<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agency_contracts', function (Blueprint $table) {
            // Set when the plan ended because its monthly hours were used up.
            $table->timestamp('hours_exhausted_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('agency_contracts', fn (Blueprint $table) => $table->dropColumn('hours_exhausted_at'));
    }
};
