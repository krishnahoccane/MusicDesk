<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;

/**
 * Issues, rotates, revokes and verifies Enterprise Connect client credentials.
 *
 * The client secret is returned in plaintext exactly once (at issue/rotate) and
 * stored only as a bcrypt hash — it can never be read back. Rotation replaces the
 * hash, so the previous secret stops working immediately. The HMAC secret is
 * generated alongside and stored encrypted (both nodes need it to sign requests).
 */
class CredentialService
{
    /** @return array{credential: EnterpriseCredential, client_id: string, client_secret: string, hmac_secret: string} */
    public function issue(User $user, string $authorizedDomain, ?string $label = null): array
    {
        $clientId = 'EC-'.Str::upper(Str::random(20));
        $clientSecret = Str::random(48);
        $hmacSecret = Str::random(48);

        $credential = EnterpriseCredential::query()->create([
            'client_id' => $clientId,
            'client_secret_hash' => Hash::make($clientSecret),
            'hmac_secret' => $hmacSecret,
            'authorized_domain' => NodeIdentity::normalize($authorizedDomain),
            'user_id' => $user->id,
            'label' => $label,
            'last_rotated_at' => now(),
        ]);

        return ['credential' => $credential, 'client_id' => $clientId, 'client_secret' => $clientSecret, 'hmac_secret' => $hmacSecret];
    }

    /** @return array{client_secret: string} the new secret, shown once; the old one is invalid immediately */
    public function rotate(EnterpriseCredential $credential): array
    {
        $clientSecret = Str::random(48);
        $credential->update([
            'client_secret_hash' => Hash::make($clientSecret),
            'last_rotated_at' => now(),
        ]);

        return ['client_secret' => $clientSecret];
    }

    public function revoke(EnterpriseCredential $credential): void
    {
        if ($credential->revoked_at === null) {
            $credential->update(['revoked_at' => now()]);
        }
    }

    /**
     * Verify a presented client id + secret. Returns the active credential on a
     * match (and records last_used_at), or null. Constant-time secret comparison
     * is handled by Hash::check.
     */
    public function verify(string $clientId, string $clientSecret): ?EnterpriseCredential
    {
        $credential = EnterpriseCredential::query()->active()->where('client_id', $clientId)->first();
        if ($credential === null || ! Hash::check($clientSecret, $credential->client_secret_hash)) {
            return null;
        }

        $credential->forceFill(['last_used_at' => now()])->saveQuietly();

        return $credential;
    }
}
