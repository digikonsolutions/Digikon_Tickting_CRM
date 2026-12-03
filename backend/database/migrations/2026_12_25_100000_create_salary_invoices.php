<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One salary invoice per employee and closed month. Reopening the month voids it; closing again issues a new
        // revision. Every amount is stored encrypted.
        Schema::create('salary_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('month', 7); // YYYY-MM
            $table->unsignedSmallInteger('revision')->default(1);
            $table->string('number', 30)->unique();
            $table->text('data'); // encrypted
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('issued_at');
            $table->dateTime('voided_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'month', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_invoices');
    }
};
