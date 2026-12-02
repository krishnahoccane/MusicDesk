<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nodes in the enterprise chain as this installation knows them. Exactly one row
 * has is_self = true (this installation). Others are the immediate parent and any
 * directly-connected children, plus any upstream nodes learned through the chain.
 *
 * Cross-installation identity is an opaque node_uuid (the other install's
 * installation id) and a normalized domain — never a cross-database foreign key.
 * The table is only created when missing and is never dropped: it records the
 * hierarchy this node participated in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enterprise_installations')) {
            return;
        }

        Schema::create('enterprise_installations', function (Blueprint $table) {
            $table->id();
            $table->uuid('node_uuid')->unique()->comment('the installation id of this node');
            $table->string('domain')->index()->comment('normalized domain, same rules as the license server');
            $table->string('role', 16)->default('leaf')->comment('root | intermediate | leaf');
            $table->string('display_name')->nullable();
            $table->boolean('is_self')->default(false)->index();
            $table->boolean('is_root')->default(false)->comment('this node is the enterprise root host');
            $table->unsignedSmallInteger('depth')->default(0)->comment('0 = root, increasing down the chain');
            $table->string('root_domain')->nullable()->comment('normalized domain of the enterprise root host, as last known');
            $table->string('root_source', 16)->nullable()->comment('portal | fallback | peer — how root_domain was learned');
            $table->json('meta')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Kept: records the enterprise hierarchy this node participated in.
    }
};
