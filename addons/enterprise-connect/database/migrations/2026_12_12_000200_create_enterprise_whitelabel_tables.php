<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * White-label configuration, the requests that carry it up the chain for central
 * approval at the root, and the authorized-domain cache.
 *
 * enterprise_user_settings — per-user white-label config set on the user edit
 * page; every flag is enforced server-side and only takes effect once approved
 * by the root (approved_by_root).
 *
 * enterprise_whitelabel_requests — a request for a child domain to be
 * white-labelled, propagated up to the root (Label A) and decided there. No
 * child domain activates without root authorization.
 *
 * enterprise_domains — the locally-cached authorization state of known domains
 * (the portal / root is the source of truth).
 *
 * Created only when missing; never dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enterprise_user_settings')) {
            Schema::create('enterprise_user_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->boolean('whitelabel_enabled')->default(false);
                $table->string('whitelabel_domain')->nullable();
                $table->boolean('qc_module_enabled')->default(false);
                $table->boolean('child_whitelabel_enabled')->default(false);
                $table->boolean('approved_by_root')->default(false)->comment('the root authorized this white-label domain');
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('enterprise_whitelabel_requests')) {
            Schema::create('enterprise_whitelabel_requests', function (Blueprint $table) {
                $table->id();
                $table->uuid('request_uuid')->unique();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete()->comment('local subject user, when this is the originating install');
                $table->string('subject_label')->nullable();
                $table->string('requested_domain');
                $table->uuid('origin_node_uuid')->nullable()->index();
                $table->string('origin_domain')->index();
                $table->string('received_from_domain')->nullable()->comment('the immediate child we received this from (downward routing of the decision)');
                $table->string('status', 12)->default('pending')->index()->comment('pending | approved | rejected');
                $table->string('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->text('reason')->nullable();
                $table->json('hop_path')->nullable()->comment('node uuids this request has passed through (loop guard)');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('enterprise_domains')) {
            Schema::create('enterprise_domains', function (Blueprint $table) {
                $table->id();
                $table->string('domain')->unique();
                $table->string('kind', 16)->default('child')->comment('root | child | whitelabel');
                $table->boolean('authorized')->default(false);
                $table->boolean('authorized_by_root')->default(false);
                $table->string('source', 16)->nullable()->comment('portal | root | local');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Kept: white-label configuration and the record of requests/decisions.
    }
};
