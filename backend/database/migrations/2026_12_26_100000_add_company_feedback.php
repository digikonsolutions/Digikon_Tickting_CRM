<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Administrators give feedback too. Company feedback has no agency or assignment; it carries the month it is about, goals,
 * and whether the employee may read it. Scores and tags stay structured so they can be analysed later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_feedback', function (Blueprint $table) {
            $table->unsignedBigInteger('agency_id')->nullable()->change();
            $table->unsignedBigInteger('assignment_id')->nullable()->change();
            $table->string('would_again', 8)->nullable()->change();
        });
        Schema::table('employee_feedback', function (Blueprint $table) {
            $table->string('source', 10)->default('agency'); // agency | company
            $table->boolean('shared')->default(true); // company feedback an administrator keeps to administrators is false
            $table->string('period', 7)->nullable(); // YYYY-MM the feedback is about
            $table->text('goals')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employee_feedback', fn (Blueprint $table) => $table->dropColumn(['source', 'shared', 'period', 'goals']));
    }
};
