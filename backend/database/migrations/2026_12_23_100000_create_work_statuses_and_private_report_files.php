<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "In a meeting" or "working outside the app", for a limited time. dateTime: never changes by itself.
        Schema::create('work_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('note', 150)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('ends_at');
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'ends_at']);
        });

        // Files on a private report. The content and the file name are stored encrypted.
        Schema::create('private_report_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('private_report_id')->constrained()->cascadeOnDelete();
            $table->boolean('from_admin')->default(false);
            $table->string('disk', 30);
            $table->string('path', 255);
            $table->text('original_name');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_report_files');
        Schema::dropIfExists('work_statuses');
    }
};
