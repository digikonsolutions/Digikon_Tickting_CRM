<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A confidential report from an employee to one administrator they choose. Subject and text are stored encrypted.
        Schema::create('private_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 24);
            $table->text('subject');
            $table->boolean('hide_name')->default(false);
            $table->string('status', 16)->default('new'); // new | reviewing | needs_info | closed
            $table->timestamps();
            $table->index(['recipient_id', 'status']);
            $table->index(['user_id', 'id']);
        });

        Schema::create('private_report_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('private_report_id')->constrained()->cascadeOnDelete();
            $table->boolean('from_admin')->default(false);
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
        });

        // Every time the recipient opens a report.
        Schema::create('private_report_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('private_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_report_views');
        Schema::dropIfExists('private_report_messages');
        Schema::dropIfExists('private_reports');
    }
};
