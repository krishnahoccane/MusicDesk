<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webhook fabric for the enterprise chain.
 *
 *  - endpoints: a subscriber URL + its signing secret and the event types it wants.
 *  - events: the canonical, immutable record of something that happened here. Each
 *    carries a globally-unique event_id (idempotency key for receivers), a
 *    per-installation monotonic sequence (ordering) and a schema version. An event
 *    that arrived from elsewhere records its source so it is never looped back.
 *  - deliveries: one row per (endpoint, event). Unique on (endpoint_id, event_id)
 *    so an event is delivered to an endpoint at most once; retries with backoff are
 *    tracked here (attempts + next_attempt_at), delivered in sequence order.
 *
 * All three are created only when missing and never dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enterprise_webhook_endpoints')) {
            Schema::create('enterprise_webhook_endpoints', function (Blueprint $table) {
                $table->id();
                $table->string('url')->comment('HTTPS subscriber URL (SSRF-checked at delivery)');
                $table->text('secret')->comment('encrypted: HMAC signing secret for this endpoint');
                $table->json('events')->nullable()->comment('subscribed event types; null/[] = all');
                $table->boolean('active')->default(true)->index();
                $table->string('description')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('last_delivered_at')->nullable();
                $table->timestamp('last_failed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('enterprise_webhook_events')) {
            Schema::create('enterprise_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->uuid('event_id')->unique()->comment('globally unique; the receiver idempotency key');
                $table->unsignedBigInteger('sequence')->index()->comment('per-installation monotonic order');
                $table->string('type')->index()->comment('e.g. release.submitted, qc.decided');
                $table->unsignedSmallInteger('version')->default(1);
                $table->json('payload')->nullable();
                $table->string('source_domain')->nullable()->comment('origin of the event; null = this installation');
                $table->boolean('received')->default(false)->comment('true if it arrived from elsewhere (never re-emitted)');
                $table->timestamp('occurred_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('enterprise_webhook_deliveries')) {
            Schema::create('enterprise_webhook_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('endpoint_id')->constrained('enterprise_webhook_endpoints')->cascadeOnDelete();
                $table->foreignId('event_id')->constrained('enterprise_webhook_events')->cascadeOnDelete();
                $table->uuid('event_uuid')->comment('denormalized for the delivery header');
                $table->unsignedBigInteger('sequence')->index()->comment('copied from the event for ordered delivery');
                $table->string('status', 12)->default('pending')->index()->comment('pending | delivered | failed | dead');
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('next_attempt_at')->nullable()->index();
                $table->unsignedSmallInteger('last_status_code')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();

                $table->unique(['endpoint_id', 'event_id'], 'enterprise_webhook_delivery_unique');
            });
        }
    }

    public function down(): void
    {
        // Kept: the webhook audit trail of what was emitted and delivered.
    }
};
