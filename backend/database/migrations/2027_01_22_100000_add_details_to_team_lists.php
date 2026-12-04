<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A list is a project: it gets a purpose, a colour, an owner and a target date, not only a name. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_lists', function (Blueprint $table): void {
            $table->string('description', 500)->nullable()->after('name');
            $table->string('color', 7)->nullable()->after('description');
            $table->foreignId('owner_id')->nullable()->after('color')->constrained('users')->nullOnDelete();
            $table->date('due_date')->nullable()->after('owner_id');
        });
    }

    public function down(): void
    {
        Schema::table('team_lists', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('owner_id');
            $table->dropColumn(['description', 'color', 'due_date']);
        });
    }
};
