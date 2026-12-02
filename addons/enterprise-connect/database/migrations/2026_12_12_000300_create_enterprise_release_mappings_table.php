<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maps a local release to its place in the enterprise chain, and is the trusted
 * source of provenance ("Submitted By … via https://child-domain").
 *
 * The originating installation id, the origin's own release id, and the ISRC/UPC
 * minted ONCE at origin are preserved here and never regenerated as the release
 * travels upstream. upstream_release_id is the id this release was given on the
 * parent (so decisions can be routed back down). A direct front-end upload has a
 * null origin node and shows no "via" URL.
 *
 * Created only when missing; never dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enterprise_release_mappings')) {
            return;
        }

        Schema::create('enterprise_release_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('release_id')->nullable()->constrained()->cascadeOnDelete()->comment('local release this maps to');
            $table->uuid('origin_node_uuid')->nullable()->index()->comment('installation that first created the release');
            $table->string('origin_domain')->nullable()->index();
            $table->unsignedBigInteger('origin_release_id')->nullable()->comment("the origin's own release id");
            $table->uuid('parent_node_uuid')->nullable()->comment('the immediate upstream node');
            $table->string('parent_domain')->nullable();
            $table->unsignedBigInteger('upstream_release_id')->nullable()->comment('id this release has on the parent');
            $table->string('upc', 14)->nullable()->comment('UPC minted at origin, carried unchanged');
            $table->json('isrcs')->nullable()->comment('track ISRCs minted at origin, carried unchanged');
            $table->string('submitted_by_name')->nullable()->comment('display name from trusted metadata');
            $table->string('via_domain')->nullable()->comment('child domain this arrived from (trusted); null for direct uploads');
            $table->string('qc_state', 20)->nullable();
            $table->json('hop_path')->nullable()->comment('node uuids traversed (loop guard)');
            $table->string('direction', 10)->default('local')->comment('local | upstream | downstream');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['release_id'], 'enterprise_release_map_release_unique');
            $table->index(['origin_node_uuid', 'origin_release_id'], 'enterprise_release_map_origin_idx');
        });
    }

    public function down(): void
    {
        // Kept: provenance of releases exchanged across the chain.
    }
};
