<?php

namespace LabelDesk\Addons\EnterpriseConnect\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LabelDesk\Addons\EnterpriseConnect\Services\Webhooks\WebhookEmitter;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;

/**
 * Inbound webhook events from a chain peer (HMAC-authenticated by AuthenticateNode).
 * Idempotent by event_id and loop-safe: an event this installation itself produced
 * (same source domain) is dropped, and a replayed event_id is a no-op.
 */
class WebhookController
{
    public function __construct(
        protected WebhookEmitter $emitter,
        protected NodeIdentity $identity,
    ) {}

    public function receive(Request $request): JsonResponse
    {
        if (! $request->attributes->has('enterprise_peer')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'event_id' => ['required', 'uuid'],
            'type' => ['required', 'string', 'max:120'],
            'payload' => ['nullable', 'array'],
            'source_domain' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'integer'],
        ]);

        // Loop prevention: never ingest an event that originated here.
        if (($data['source_domain'] ?? null) === $this->identity->domain()) {
            return response()->json(['ignored' => 'loop'], 202);
        }

        $event = $this->emitter->ingest(
            $data['event_id'], $data['type'], $data['payload'] ?? [],
            $data['source_domain'] ?? null, (int) ($data['version'] ?? 1),
        );

        return response()->json(['stored' => true, 'event_id' => $event->event_id]);
    }
}
