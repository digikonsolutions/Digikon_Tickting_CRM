<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LINKS = [
        'Digikon Dedicated Builder' => 'https://whop.com/checkout/plan_PcMMVNaRrteqG',
        'Agency AI Automation Partner' => 'https://whop.com/checkout/plan_bQmBCjDJJgT7P',
    ];

    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->string('payment_url', 500)->nullable()->after('billing_cycle');
        });

        foreach (self::LINKS as $name => $url) {
            DB::table('plans')->where('name', $name)->update(['payment_url' => $url]);
        }
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('payment_url');
        });
    }
};
