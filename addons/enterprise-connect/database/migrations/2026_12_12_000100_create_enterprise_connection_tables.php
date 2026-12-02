<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connections and credentials for node-to-node authentication.
 *
 * enterprise_credentials — credentials THIS installation issued to an inbound
 * consumer (a child, or a profile credential for API access). The client secret
 * is stored only as a hash (shown once at issue); the HMAC secret is stored
 * encrypted because both sides need it to sign/verify.
 *
 * enterprise_connections — a link to another node. direction "to_parent" is this
 * child's single connection to its immediate parent (holds the parent endpoint
 * and the credentials the parent issued to us, encrypted because we must present
 * them). direction "from_child" is a parent's record of a connected child.
 *
 * Created only when missing; never dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enterprise_credentials')) {
            Schema::create('enterprise_credentials', function (Blueprint $table) {
                $table->id();
                $table->string('client_id', 64)->unique();
                $table->string('client_secret_hash');
                $table->text('hmac_secret')->comment('encrypted: shared HMAC secret for this credential');
                $table->string('authorized_domain')->index()->comment('normalized domain this credential may act from');
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete()->comment('the issuing/owning user');
                $table->string('label')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('last_rotated_at')->nullable();
                $table->timestamp('revoked_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('enterprise_connections')) {
            Schema::create('enterprise_connections', function (Blueprint $table) {
                $table->id();
                $table->string('direction', 12)->index()->comment('to_parent | from_child');
                $table->string('remote_domain')->index()->comment('normalized domain of the other node');
                $table->uuid('remote_node_uuid')->nullable()->index();
                $table->string('parent_endpoint')->nullable()->comment('to_parent: HTTPS base URL of the parent API (SSRF-checked)');
                $table->string('client_id', 64)->nullable();
                $table->text('client_secret')->nullable()->comment('to_parent: encrypted secret the parent issued to us');
                $table->text('hmac_secret')->nullable()->comment('encrypted: shared HMAC secret');
                $table->foreignId('credential_id')->nullable()->constrained('enterprise_credentials')->nullOnDelete()->comment('from_child: the credential we issued to that child');
                $table->string('status', 12)->default('pending')->index()->comment('pending | connected | revoked');
                $table->unsignedSmallInteger('depth')->default(0)->comment('this node depth relative to root, as told by the parent');
                $table->json('meta')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('last_check_in_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();

                $table->unique(['direction', 'remote_domain'], 'enterprise_conn_dir_domain_unique');
            });
        }
    }

    public function down(): void
    {
        // Kept: records of the enterprise connections this node held.
    }
};
