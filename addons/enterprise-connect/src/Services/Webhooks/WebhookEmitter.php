<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Webhooks;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookDelivery;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookEndpoint;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookEvent;

/**
 * Records a local event and fans out one pending delivery per subscribed, active
 * endpoint. Idempotent and loop-safe:
 *
 *  - an event with an id already seen is never recorded twice (the receiver's key);
 *  - an event that ARRIVED from elsewhere is stored as received and never fanned
 *    out again, so a webhook cannot loop around the chain;
 *  - the per-installation sequence is monotonic, so deliveries keep their order.
 */
class WebhookEmitter
{
    /**
     * Emit a locally-produced event.
     *
     * @param  array<string, mixed>  $payload
     */
    public function emit(string $type, array $payload, int $version = 1): EnterpriseWebhookEvent
    {
        return $this->record($type, $payload, (string) Str::uuid(), source: null, received: false, version: $version);
    }

    /**
     * Ingest an event that arrived from another node. Deduplicated by event_id and
     * never re-delivered (loop prevention). Returns the stored event, or the
     * existing one if this id was already seen.
     *
     * @param  array<string, mixed>  $payload
     */
    public function ingest(string $eventUuid, string $type, array $payload, ?string $sourceDomain, int $version = 1): EnterpriseWebhookEvent
    {
        $existing = EnterpriseWebhookEvent::query()->where('event_id', $eventUuid)->first();
        if ($existing) {
            return $existing; // idempotent: a replay is a no-op
        }

        return $this->record($type, $payload, $eventUuid, source: $sourceDomain ?: 'unknown', received: true, version: $version);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function record(string $type, array $payload, string $eventUuid, ?string $source, bool $received, int $version): EnterpriseWebhookEvent
    {
        return DB::transaction(function () use ($type, $payload, $eventUuid, $source, $received, $version) {
            $existing = EnterpriseWebhookEvent::query()->where('event_id', $eventUuid)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $sequence = (int) EnterpriseWebhookEvent::query()->max('sequence') + 1;

            $event = EnterpriseWebhookEvent::query()->create([
                'event_id' => $eventUuid,
                'sequence' => $sequence,
                'type' => $type,
                'version' => $version,
                'payload' => $payload,
                'source_domain' => $source,
                'received' => $received,
                'occurred_at' => now(),
            ]);

            if (! $received) {
                $this->fanOut($event);
            }

            return $event;
        });
    }

    protected function fanOut(EnterpriseWebhookEvent $event): void
    {
        foreach (EnterpriseWebhookEndpoint::query()->active()->get() as $endpoint) {
            if (! $endpoint->wants($event->type)) {
                continue;
            }

            EnterpriseWebhookDelivery::query()->firstOrCreate(
                ['endpoint_id' => $endpoint->id, 'event_id' => $event->id],
                [
                    'event_uuid' => $event->event_id,
                    'sequence' => $event->sequence,
                    'status' => EnterpriseWebhookDelivery::PENDING,
                    'attempts' => 0,
                    'next_attempt_at' => now(),
                ],
            );
        }
    }
}
