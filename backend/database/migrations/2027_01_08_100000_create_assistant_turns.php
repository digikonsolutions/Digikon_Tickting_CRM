<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per typed message and the answer it got, so weak answers can be found and fixed. The message is cut short
        // and never kept when it looks like a password or key.
        Schema::create('assistant_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agency_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role', 30);
            $table->string('channel', 10); // rules | pick | talk
            $table->string('message', 300)->nullable();
            $table->boolean('understood')->default(false);
            $table->boolean('used_ai')->default(false);
            $table->string('answer_title', 150)->nullable();
            $table->string('rating', 4)->nullable(); // up | down
            $table->string('comment', 300)->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamps();
            $table->index(['rating', 'created_at']);
            $table->index(['understood', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_turns');
    }
};
