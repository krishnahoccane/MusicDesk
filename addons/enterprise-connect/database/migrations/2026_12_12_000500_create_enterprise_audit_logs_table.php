<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enterprise-specific audit trail: connection handshakes, white-label decisions,
 * QC configuration changes, credential issuance/rotation and cross-node events.
 * Separate from the core activity log so chain operations are reviewable on their
 * own. Append-only; created when missing, never dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enterprise_audit_logs')) {
            return;
        }

        Schema::create('enterprise_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('action')->index()->comment('e.g. connection.connected, whitelabel.approved, qc.config');
            $table->string('summary');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name')->nullable()->comment('kept on the row so the trail survives user deletion');
            $table->string('peer_domain')->nullable()->comment('the other node involved, if any');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        // Kept: the enterprise audit trail.
    }
};
