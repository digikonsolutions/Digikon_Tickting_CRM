<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A client's monthly report shared as a link. The report is frozen when shared (`payload`), so the link always shows
 * what the owner sent, and opening it costs nothing. The token is looked up by its hash and kept encrypted, so the owner can copy the link again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_report_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('month', 7);
            $table->string('token_hash', 64)->unique();
            $table->text('token');
            $table->json('payload');
            $table->unsignedInteger('views')->default(0);
            $table->timestamp('last_viewed_at')->nullable();
            $table->dateTime('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['agency_id', 'client_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_report_shares');
    }
};
