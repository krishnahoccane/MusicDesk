<?php

/**
 * Enterprise Connect configuration.
 *
 * These are safe defaults. Secrets (client secrets, HMAC keys, the parent
 * endpoint) are never stored here — they live in the addon's own tables
 * (hashed / encrypted) or in the core settings table (type "encrypted").
 */
return [
    // Settings group used in the core settings table (settings()->get('enterprise.*')).
    'settings_group' => 'enterprise',

    // Signed request freshness window (seconds) for HMAC-authenticated node-to-node calls.
    'signature_skew' => 300,

    // How long a seen nonce is remembered to block replays (seconds).
    'nonce_ttl' => 600,

    // Email OTP for credential issuance.
    'otp' => [
        'length' => 6,
        'ttl' => 600,        // seconds the code is valid
        'max_attempts' => 5, // wrong-code attempts before the code is burned
    ],

    // Per-credential request throttling (requests per minute) for inbound node traffic.
    'throttle' => [
        'per_minute' => 120,
        'auth_per_minute' => 10, // connect / credential / OTP attempts
    ],

    // Webhook delivery retry schedule (seconds between attempts); last value repeats.
    'webhook_retry_backoff' => [60, 300, 900, 3600, 21600],
    'webhook_max_attempts' => 8,

    // Maximum chain depth we will route through (loop / runaway guard).
    'max_chain_depth' => 12,

    // Chunked media transfer.
    'media' => [
        'chunk_bytes' => 5 * 1024 * 1024,         // 5 MiB chunks
        'max_audio_bytes' => 1024 * 1024 * 1024,  // 1 GiB per master
        'max_artwork_bytes' => 64 * 1024 * 1024,  // 64 MiB per image
        'allowed_audio_mimes' => ['audio/wav', 'audio/x-wav', 'audio/flac', 'audio/x-flac', 'audio/mpeg', 'audio/aiff', 'audio/x-aiff'],
        'allowed_image_mimes' => ['image/jpeg', 'image/png'],
    ],

    /*
     * SSRF guard: a parent endpoint / webhook URL must be HTTPS and must NOT
     * resolve to any of these. Hostnames are resolved and re-checked at request
     * time to defeat DNS rebinding.
     */
    'ssrf' => [
        'require_https' => true,
        'blocked_cidrs' => [
            '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',
            '169.254.0.0/16', '100.64.0.0/10', '0.0.0.0/8',
            '::1/128', 'fc00::/7', 'fe80::/10', '::/128',
        ],
        'blocked_hosts' => ['localhost', 'metadata.google.internal'],
        'blocked_host_suffixes' => ['.local', '.internal', '.localhost', '.test'],
        'blocked_literals' => ['169.254.169.254', '[fd00:ec2::254]', 'fd00:ec2::254'],
    ],

    /*
     * Root-host detection: when the portal enterprise endpoint is unavailable,
     * fall back to this locally-configured, portal-key-verified root domain
     * (empty = unknown, treated as "not root, pending portal"). Never derived
     * from the HTTP Host header.
     */
    'root_host_fallback_domain' => env('ENTERPRISE_ROOT_HOST_DOMAIN', ''),
];
