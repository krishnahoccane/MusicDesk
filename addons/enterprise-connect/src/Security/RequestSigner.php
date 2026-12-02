<?php

namespace LabelDesk\Addons\EnterpriseConnect\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Authenticates node-to-node (child↔parent) and webhook requests with an
 * HMAC-SHA256 signature over a canonical string, plus a timestamp freshness
 * window and a single-use nonce to defeat replay.
 *
 * Canonical string (newline-joined, order fixed):
 *   METHOD \n /path \n timestamp \n nonce \n sha256(body)
 *
 * Signatures are compared with hash_equals (constant time). verify() also checks
 * the timestamp is within the configured skew and that the nonce has not been
 * seen; a seen nonce is remembered for nonce_ttl so a captured request cannot be
 * resent.
 */
class RequestSigner
{
    public const HEADER_TIMESTAMP = 'X-Enterprise-Timestamp';

    public const HEADER_NONCE = 'X-Enterprise-Nonce';

    public const HEADER_SIGNATURE = 'X-Enterprise-Signature';

    public const HEADER_CLIENT = 'X-Enterprise-Client-Id';

    public function signature(string $secret, string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        $canonical = implode("\n", [
            strtoupper($method),
            $this->normalizePath($path),
            (string) $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Headers for an outbound signed request.
     *
     * @return array<string, string>
     */
    public function headers(string $secret, string $method, string $path, string $body, ?string $clientId = null): array
    {
        $timestamp = time();
        $nonce = (string) Str::uuid();

        $headers = [
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => $this->signature($secret, $method, $path, $timestamp, $nonce, $body),
        ];
        if ($clientId !== null) {
            $headers[self::HEADER_CLIENT] = $clientId;
        }

        return $headers;
    }

    /**
     * Verify an inbound signed request. Consumes the nonce on success so the same
     * request cannot be replayed.
     */
    public function verify(string $secret, string $method, string $path, int $timestamp, string $nonce, string $body, string $signature): bool
    {
        $skew = (int) config('enterprise-connect.signature_skew', 300);
        if ($nonce === '' || abs(time() - $timestamp) > $skew) {
            return false;
        }

        $expected = $this->signature($secret, $method, $path, $timestamp, $nonce, $body);
        if (! hash_equals($expected, $signature)) {
            return false;
        }

        return $this->consumeNonce($nonce);
    }

    /** False if the nonce was already seen (replay); otherwise remembers it and returns true. */
    protected function consumeNonce(string $nonce): bool
    {
        $ttl = (int) config('enterprise-connect.nonce_ttl', 600);
        $key = 'enterprise:nonce:'.hash('sha256', $nonce);

        // add() is atomic: it only succeeds if the key is not already present.
        return Cache::add($key, 1, $ttl);
    }

    protected function normalizePath(string $path): string
    {
        $path = parse_url($path, PHP_URL_PATH) ?: $path;

        return '/'.ltrim((string) $path, '/');
    }
}
