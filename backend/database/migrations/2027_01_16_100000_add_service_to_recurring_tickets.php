<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A recurring ticket remembers its service and the answers to that service's questions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_ticket_schedules', function (Blueprint $table): void {
            $table->string('service', 40)->nullable();
            $table->string('service_type', 60)->nullable();
            $table->json('service_answers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_ticket_schedules', function (Blueprint $table): void {
            $table->dropColumn(['service', 'service_type', 'service_answers']);
        });
    }
};
