<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The employee's own dashboard: requests, announcements, shared documents, presence questions and notices. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 24);
            $table->string('subject', 150);
            $table->text('details');
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('status', 16)->default('open'); // open | needs_info | approved | refused | done | cancelled
            $table->timestamp('due_at')->nullable(); // when a reply is expected
            $table->timestamp('reminded_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['assignee_id', 'status']);
            $table->index(['user_id', 'id']);
            $table->index(['status', 'due_at']);
        });

        Schema::create('employee_request_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('from_admin')->default(false);
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('employee_request_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('disk', 30);
            $table->string('path', 255);
            $table->string('original_name', 150);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16); // announcement | policy
            $table->string('title', 150);
            $table->text('body');
            $table->boolean('requires_ack')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('announcement_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('acknowledged_at')->useCurrent();
            $table->unique(['announcement_id', 'user_id'], 'announcement_ack_unique');
        });

        // A document is invisible to the employee until it is shared. Payslips carry the month they are for.
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->string('period', 7)->nullable(); // YYYY-MM
            $table->timestamp('shared_at')->nullable();
        });

        // The last time the browser extension said the computer was in use (only while presence checking is on).
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('computer_active_at')->nullable();
        });

        Schema::create('presence_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->string('kind', 32);
            // observed | reminded | flagged | explained | accepted | corrected | noticed | cleared
            $table->string('status', 16)->default('observed');
            $table->json('evidence'); // times only
            // dateTime, not timestamp: MariaDB would reset a first NOT NULL timestamp on every update.
            $table->dateTime('first_seen_at');
            $table->timestamp('flagged_at')->nullable();
            $table->text('explanation')->nullable();
            $table->timestamp('explained_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'work_date', 'kind']);
            $table->index(['status', 'work_date']);
        });

        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('presence_case_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject', 150);
            $table->text('body');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'acknowledged_at']);
        });

        Schema::create('notice_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('from_admin')->default(false);
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_replies');
        Schema::dropIfExists('notices');
        Schema::dropIfExists('presence_cases');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('computer_active_at'));
        Schema::table('employee_documents', fn (Blueprint $table) => $table->dropColumn(['period', 'shared_at']));
        Schema::dropIfExists('announcement_acknowledgements');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('employee_request_files');
        Schema::dropIfExists('employee_request_messages');
        Schema::dropIfExists('employee_requests');
    }
};
