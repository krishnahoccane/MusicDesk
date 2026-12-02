<?php

namespace LabelDesk\Addons\EnterpriseConnect\Support;

use App\Models\LicenseActivation;
use App\Services\Installation\InstallationState;
use App\Services\License\Data\ActivationContext;
use Throwable;

/**
 * This installation's stable identity in the enterprise chain:
 *  - uuid():   the installation id (stable UUID from the install lock file).
 *  - domain(): the normalized canonical domain derived from config('app.url'),
 *              using exactly the license server's normalization rules.
 *
 * The HTTP Host header is deliberately NOT used: authorization decisions (such
 * as root-host detection) must rest on the licensed/registered domain, not on a
 * header an attacker controls. hostHeaderDomain() is exposed only so callers can
 * WARN on a mismatch, never to authorize.
 */
class NodeIdentity
{
    public function __construct(protected InstallationState $installation) {}

    public function uuid(): ?string
    {
        return $this->installation->installationId();
    }

    /**
     * The installation's own URL. Prefers the licensed activation's
     * application_url (the source of truth the licensing layer uses, and what a
     * host migration updates), falling back to config('app.url').
     */
    public function applicationUrl(): string
    {
        try {
            $url = LicenseActivation::query()->latest('id')->value('application_url');
            if (is_string($url) && $url !== '') {
                return rtrim($url, '/');
            }
        } catch (Throwable) {
            // no activation table / not installed yet
        }

        return rtrim((string) config('app.url'), '/');
    }

    public function domain(): string
    {
        return ActivationContext::normalizeDomain($this->applicationUrl());
    }

    public static function normalize(string $value): string
    {
        return ActivationContext::normalizeDomain($value);
    }

    /** For mismatch warnings only — never use this to authorize. */
    public function hostHeaderDomain(?string $host): ?string
    {
        return $host ? ActivationContext::normalizeDomain($host) : null;
    }

    public function hostMatchesCanonical(?string $host): bool
    {
        $h = $this->hostHeaderDomain($host);

        return $h !== null && $h === $this->domain();
    }
}
