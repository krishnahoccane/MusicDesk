<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Webhooks;

use Illuminate\Support\Facades\Http;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookDelivery;
use LabelDesk\Addons\EnterpriseConnect\Security\SsrfGuard;
use LabelDesk\Addons\EnterpriseConnect\Security\WebhookSigner;
use Throwable;

/**
 * Delivers due webhook deliveries, HMAC-signed over SSRF-checked HTTPS. Called by
 * the add-on's background task (no cron). Deliveries go out in sequence order per
 * endpoint; a failure is retried on the configured backoff schedule until it
 * succeeds or the attempt cap is reached (then it is left dead, not retried
 * forever). Every send carries the event id so a receiver can be idempotent.
 */
class WebhookDispatcher
{
    public function __construct(
        protected WebhookSigner $signer,
        protected SsrfGuard $ssrf,
    ) {}

    /**
     * Deliver everything due now. Returns the number of deliveries attempted.
     */
    public function runDue(int $limit = 100): int
    {
        $due = EnterpriseWebhookDelivery::query()
            ->whereIn('status', [EnterpriseWebhookDelivery::PENDING, EnterpriseWebhookDelivery::FAILED])
            ->where('next_attempt_at', '<=', now())
            ->orderBy('sequence') // preserve event order per the monotonic sequence
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $attempted = 0;
        foreach ($due as $delivery) {
            $this->attempt($delivery);
            $attempted++;
        }

        return $attempted;
    }

    public function attempt(EnterpriseWebhookDelivery $delivery): void
    {
        $delivery->loadMissing(['endpoint', 'event']);
        $endpoint = $delivery->endpoint;
        $event = $delivery->event;

        if ($endpoint === null || $event === null || ! $endpoint->active) {
            $delivery->update(['status' => EnterpriseWebhookDelivery::DEAD, 'last_error' => 'Endpoint or event unavailable.']);

            return;
        }

        $body = json_encode([
            'event_id' => $event->event_id,
            'type' => $event->type,
            'version' => $event->version,
            'sequence' => $event->sequence,
            'occurred_at' => optional($event->occurred_at)->toISOString(),
            'source' => $event->source_domain,
            'data' => $event->payload,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $attempts = $delivery->attempts + 1;

        try {
            $this->ssrf->assertUrl($endpoint->url); // re-check at send time (DNS rebinding)

            $headers = $this->signer->headers(
                $endpoint->secret, (string) $body, $event->event_id, (string) $delivery->id, $event->type, $event->source_domain,
            );

            $response = Http::withHeaders($headers + ['User-Agent' => 'LabelDesk-EnterpriseConnect/1.0'])
                ->withBody((string) $body, 'application/json')
                ->timeout(20)
                ->post($endpoint->url);

            if ($response->successful()) {
                $delivery->update([
                    'status' => EnterpriseWebhookDelivery::DELIVERED,
                    'attempts' => $attempts,
                    'last_status_code' => $response->status(),
                    'last_error' => null,
                    'delivered_at' => now(),
                    'next_attempt_at' => null,
                ]);
                $endpoint->update(['last_delivered_at' => now()]);

                return;
            }

            $this->fail($delivery, $attempts, (int) $response->status(), 'HTTP '.$response->status());
        } catch (Throwable $e) {
            $this->fail($delivery, $attempts, null, $e->getMessage());
        }
    }

    protected function fail(EnterpriseWebhookDelivery $delivery, int $attempts, ?int $code, string $error): void
    {
        $max = (int) config('enterprise-connect.webhook_max_attempts', 8);
        $dead = $attempts >= $max;

        $delivery->update([
            'status' => $dead ? EnterpriseWebhookDelivery::DEAD : EnterpriseWebhookDelivery::FAILED,
            'attempts' => $attempts,
            'last_status_code' => $code,
            'last_error' => $error,
            'next_attempt_at' => $dead ? null : now()->addSeconds($this->backoff($attempts)),
        ]);

        $delivery->endpoint?->update(['last_failed_at' => now()]);
    }

    /** Seconds to wait before attempt #$attempts; the last configured value repeats. */
    protected function backoff(int $attempts): int
    {
        $schedule = (array) config('enterprise-connect.webhook_retry_backoff', [60, 300, 900, 3600, 21600]);
        $index = max(0, min($attempts - 1, count($schedule) - 1));

        return (int) ($schedule[$index] ?? 3600);
    }
}
