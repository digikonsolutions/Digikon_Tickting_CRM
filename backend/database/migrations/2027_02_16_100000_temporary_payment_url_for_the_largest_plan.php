<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * TEMPORARY: the $3,499 plan has no checkout of its own yet, so it borrows the $1,499 one. Only fills a plan that has no
 * link; an admin can replace it with the real one at any time, and this never overwrites it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plans')->where('name', 'White Label AI Systems Pod')->whereNull('payment_url')
            ->update(['payment_url' => 'https://whop.com/checkout/plan_bQmBCjDJJgT7P']);
    }

    public function down(): void
    {
        DB::table('plans')->where('name', 'White Label AI Systems Pod')->where('payment_url', 'https://whop.com/checkout/plan_bQmBCjDJJgT7P')
            ->update(['payment_url' => null]);
    }
};