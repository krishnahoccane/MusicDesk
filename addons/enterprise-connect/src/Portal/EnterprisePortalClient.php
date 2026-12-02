<?php

namespace LabelDesk\Addons\EnterpriseConnect\Portal;

use App\Models\Plugin;
use App\Services\License\LicenseAuthority;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use Throwable;

/**
 * Live implementation of the portal enterprise endpoints. HTTPS-only to the
 * hard-coded license authority (no env can repoint it), authenticated with this
 * installation's enterprise add-on license token.
 *
 * It MUST degrade gracefully: the portal-side endpoint is specified in
 * docs/MUSICDESK_LICENSING_PORTAL_UPDATES.md and may not exist yet, so every
 * failure (absent endpoint, offline, malformed answer) returns null and the
 * detector falls back to its locally-configured root domain. This method never
 * throws.
 */
class EnterprisePortalClient implements EnterprisePortalContract
{
    public function __construct(protected NodeIdentity $identity) {}

    public function rootHost(): ?RootHostInfo
    {
        $token = $this->addonToken();
        if ($token === null) {
            return null;
        }

        try {
            $url = LicenseAuthority::apiBaseUrl().'/enterprise/root-host';
            if (! str_starts_with($url, 'https://')) {
                return null; // never speak plaintext to the authority
            }

            $response = Http::asJson()
                ->timeout(8)
                ->withHeaders(['User-Agent' => 'LabelDesk-EnterpriseConnect/1.0'])
                ->post($url, [
                    'token' => $token,
                    'domain' => $this->identity->domain(),
                    'instance_id' => $this->identity->uuid(),
                ]);

            if (! $response->successful()) {
                return null;
            }

            $root = $this->normalizedString($response->json('root_domain'));
            if ($root === null) {
                return null;
            }

            return new RootHostInfo(
                rootDomain: $root,
                isRoot: (bool) $response->json('is_root'),
            );
        } catch (Throwable $e) {
            Log::debug('EnterpriseConnect: portal root-host lookup failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    protected function addonToken(): ?string
    {
        try {
            $token = Plugin::query()->where('addon', 'enterprise_connect')->value('license_token');

            return is_string($token) && $token !== '' ? $token : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function normalizedString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return NodeIdentity::normalize($value);
    }
}
