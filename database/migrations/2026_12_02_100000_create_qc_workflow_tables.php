<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4.4.1: the Quality Control module — configurable sequential QC workflows, their steps and
 * reviewer assignments, and per-release QC submissions with a step-by-step execution record,
 * comments and an immutable audit trail. Each submission keeps a snapshot of the workflow it
 * started with, so later changes to a workflow never affect submissions already in progress.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('qc_workflows')) {
            Schema::create('qc_workflows', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('description', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('qc_steps')) {
            Schema::create('qc_steps', function (Blueprint $table) {
                $table->id();
                $table->foreignId('qc_workflow_id')->constrained('qc_workflows')->cascadeOnDelete();
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->text('instructions')->nullable();
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();
                $table->index(['qc_workflow_id', 'position']);
            });
        }

        if (! Schema::hasTable('qc_step_user')) {
            Schema::create('qc_step_user', function (Blueprint $table) {
                $table->foreignId('qc_step_id')->constrained('qc_steps')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->primary(['qc_step_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('qc_submissions')) {
            Schema::create('qc_submissions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('release_id')->constrained('releases')->cascadeOnDelete();
                $table->foreignId('qc_workflow_id')->nullable()->constrained('qc_workflows')->nullOnDelete();
                $table->unsignedInteger('revision')->default(1);
                $table->string('status', 20)->default('pending')->index();   // pending|in_progress|approved|rejected|reverted
                $table->string('reverted_to', 10)->nullable();               // step|user (while status = reverted)
                $table->json('workflow_snapshot');                            // steps + assignments at submission time
                $table->unsignedInteger('current_step')->nullable();          // 0-based index into the snapshot
                $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['release_id', 'revision']);
            });
        }

        if (! Schema::hasTable('qc_step_executions')) {
            Schema::create('qc_step_executions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('qc_submission_id')->constrained('qc_submissions')->cascadeOnDelete();
                $table->unsignedInteger('step_index');
                $table->string('name', 120);                                  // snapshot of the step name
                $table->string('status', 20)->default('pending');             // pending|active|approved|rejected|reverted|invalidated
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('decision', 20)->nullable();                   // approve|reject|revert
                $table->text('reason')->nullable();
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();
                $table->unique(['qc_submission_id', 'step_index']);
            });
        }

        if (! Schema::hasTable('qc_comments')) {
            Schema::create('qc_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('qc_submission_id')->constrained('qc_submissions')->cascadeOnDelete();
                $table->unsignedInteger('step_index')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('body');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('qc_events')) {
            Schema::create('qc_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('qc_submission_id')->nullable()->constrained('qc_submissions')->nullOnDelete();
                $table->foreignId('release_id')->constrained('releases')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_name', 120)->nullable();                 // snapshot, so the trail survives user deletion
                $table->string('action', 40);
                $table->unsignedInteger('step_index')->nullable();
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20)->nullable();
                $table->text('reason')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->nullable()->index();          // audit rows are never updated
                $table->index(['release_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['qc_events', 'qc_comments', 'qc_step_executions', 'qc_submissions', 'qc_step_user', 'qc_steps', 'qc_workflows'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
