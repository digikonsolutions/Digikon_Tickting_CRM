<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Team tasks, Stage F: a space's own status steps, fields, templates and rules, and tasks that wait for others. */
return new class extends Migration
{
    public function up(): void
    {
        // A step is a space's own name inside one of the five statuses, so everything that counts by status keeps working.
        Schema::create('team_statuses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 30);
            $table->string('base', 20);
            $table->timestamps();
            $table->unique(['team_space_id', 'name']);
        });

        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->unsignedBigInteger('team_status_id')->nullable()->index();
        });

        Schema::create('team_fields', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('type', 10);
            $table->json('options')->nullable();
            $table->timestamps();
            $table->unique(['team_space_id', 'name']);
        });

        Schema::create('team_field_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->foreignId('team_field_id')->constrained('team_fields')->cascadeOnDelete();
            $table->string('value', 500);
            $table->unique(['team_task_id', 'team_field_id']);
        });

        Schema::create('team_dependencies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->foreignId('waits_for_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->unique(['team_task_id', 'waits_for_id']);
        });

        Schema::create('team_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('name', 80);
            $table->json('data');
            $table->timestamps();
            $table->unique(['team_space_id', 'name']);
        });

        Schema::create('team_automations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_space_id')->constrained('team_spaces')->cascadeOnDelete();
            $table->string('trigger', 20);
            $table->string('action', 20);
            $table->string('action_value', 160)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['team_automations', 'team_templates', 'team_dependencies', 'team_field_values', 'team_fields', 'team_statuses'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('team_tasks', function (Blueprint $table): void {
            $table->dropIndex(['team_status_id']);
            $table->dropColumn('team_status_id');
        });
    }
};
