<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The optional second sign-in step of an administrator: an authenticator app, with one-time recovery codes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery')->nullable();
            $table->timestamp('two_factor_enabled_at')->nullable();
            // The last time step a code was accepted for, so a seen code cannot be used again.
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery', 'two_factor_enabled_at', 'two_factor_last_step']);
        });
    }
};
