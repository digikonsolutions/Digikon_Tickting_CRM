<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lending hours (docs/manager-workspace-plan.md, phase 4). A lent ticket stays in its project; the days it needs move,
 * inside that project's hours, from the project's employee to the helper. So the project's total, and everything that
 * adds it up, stays the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_loans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('helper_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->decimal('hours', 5, 2);
            // The helper's days, and the days taken from the project's employee.
            $table->json('days');
            $table->json('taken');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['helper_id', 'ended_at']);
        });

        Schema::table('tickets', function (Blueprint $table): void {
            // Who works the ticket while it is lent; empty means the project's employee.
            $table->foreignId('helper_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('work_item_allocations', function (Blueprint $table): void {
            $table->boolean('is_lent')->default(false);
            // A project can now have two people on one date. The new key is added first: MySQL needs one on work_item_id.
            $table->unique(['work_item_id', 'work_date', 'employee_id'], 'work_item_allocations_person_unique');
        });
        Schema::table('work_item_allocations', function (Blueprint $table): void {
            $table->dropUnique(['work_item_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::table('work_item_allocations', function (Blueprint $table): void {
            $table->unique(['work_item_id', 'work_date']);
        });
        Schema::table('work_item_allocations', function (Blueprint $table): void {
            $table->dropUnique('work_item_allocations_person_unique');
            $table->dropColumn('is_lent');
        });
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('helper_id');
        });
        Schema::dropIfExists('ticket_loans');
    }
};
