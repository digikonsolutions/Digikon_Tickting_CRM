<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Ask support about this": the support ticket an owner made from a client's conversation.
        Schema::table('desk_threads', function (Blueprint $table) {
            $table->foreignId('support_ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->timestamp('support_asked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('desk_threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('support_ticket_id');
            $table->dropColumn('support_asked_at');
        });
    }
};
