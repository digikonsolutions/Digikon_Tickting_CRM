<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agency's Meta or Google ad account (reached by invitation only, so there is no field for a password) and the
 * monthly results typed in for it. Ad spend is recorded here and never touches plan hours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('end_client_id')->nullable()->constrained('end_clients')->nullOnDelete();
            $table->string('platform', 10);
            $table->string('name', 120);
            $table->string('account_ref', 60)->nullable();
            $table->string('access_status', 10)->default('waiting');
            $table->decimal('monthly_budget', 12, 2)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('note', 500)->nullable();
            $table->timestamp('tasks_made_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ad_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ad_account_id')->constrained('ad_accounts')->cascadeOnDelete();
            $table->string('month', 7);
            $table->decimal('spend', 12, 2)->default(0);
            $table->unsignedBigInteger('impressions')->nullable();
            $table->unsignedBigInteger('clicks')->nullable();
            $table->unsignedBigInteger('leads')->nullable();
            $table->unsignedBigInteger('conversions')->nullable();
            $table->text('summary')->nullable();
            $table->text('next_steps')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['ad_account_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_reports');
        Schema::dropIfExists('ad_accounts');
    }
};
