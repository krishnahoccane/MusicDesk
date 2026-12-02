<?php

namespace LabelDesk\Addons\EnterpriseConnect\Security;

/**
 * HMAC-SHA256 signing for outbound webhooks. The signature covers the timestamp
 * and the exact body, so a receiver can reject a replayed or altered payload. The
 * delivery id and event id travel in headers; the event id is the receiver's
 * idempotency key.
 */
class WebhookSigner
{
    public const HEADER_TIMESTAMP = 'X-Enterprise-Webhook-Timestamp';

    public const HEADER_SIGNATURE = 'X-Enterprise-Webhook-Signature';

    public const HEADER_EVENT = 'X-Enterprise-Webhook-Event';

    public const HEADER_DELIVERY = 'X-Enterprise-Webhook-Delivery';

    public const HEADER_TYPE = 'X-Enterprise-Webhook-Type';

    public const HEADER_SOURCE = 'X-Enterprise-Webhook-Source';

    public function signature(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp."\n".$body, $secret);
    }

    /**
     * @return array<string, string>
     */
    public function headers(string $secret, string $body, string $eventUuid, string $deliveryUuid, string $type, ?string $source, ?int $timestamp = null): array
    {
        $timestamp ??= now()->timestamp;

        return [
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_SIGNATURE => $this->signature($secret, $timestamp, $body),
            self::HEADER_EVENT => $eventUuid,
            self::HEADER_DELIVERY => $deliveryUuid,
            self::HEADER_TYPE => $type,
            self::HEADER_SOURCE => $source ?? '',
        ];
    }

    public function verify(string $secret, int $timestamp, string $body, string $signature, int $skew = 300): bool
    {
        if (abs(now()->timestamp - $timestamp) > $skew) {
            return false;
        }

        return hash_equals($this->signature($secret, $timestamp, $body), $signature);
    }
}
