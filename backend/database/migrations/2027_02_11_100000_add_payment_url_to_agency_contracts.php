<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A pay link on the contract itself, for custom contracts or any plan without its own checkout link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agency_contracts', function (Blueprint $table): void {
            $table->string('payment_url', 500)->nullable()->after('billing_cycle');
        });
    }

    public function down(): void
    {
        Schema::table('agency_contracts', function (Blueprint $table): void {
            $table->dropColumn('payment_url');
        });
    }
};
