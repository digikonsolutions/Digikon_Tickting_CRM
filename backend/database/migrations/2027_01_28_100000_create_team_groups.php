<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A smaller delivery group inside a department, with its own team lead.
        Schema::create('team_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 80);
            $table->foreignId('lead_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['team_space_id', 'name']);
        });

        Schema::create('team_group_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_group_id')->constrained('team_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['team_group_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_group_members');
        Schema::dropIfExists('team_groups');
    }
};
