<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row for every call made to the AI helper: who asked, what it cost, and the reply for reuse.
        Schema::create('ai_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose', 40);
            $table->string('driver', 20);
            $table->string('model', 60);
            $table->string('status', 10); // pending | ok | failed
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 12, 8)->default(0);
            $table->string('input_hash', 64);
            $table->json('reply')->nullable();
            $table->timestamps();
            $table->index(['agency_id', 'input_hash']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usages');
    }
};
