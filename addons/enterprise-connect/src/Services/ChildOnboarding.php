<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Security\SsrfGuard;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use RuntimeException;

/**
 * The child installation's side of onboarding:
 *   1. a child is detected (it is not the root host),
 *   2. production is locked until it connects,
 *   3. the operator enters the parent endpoint + the client id/secret the parent
 *      issued, and "Connect to Parent" performs the handshake,
 *   4. on success the connection is stored (secrets encrypted), the shared HMAC
 *      secret is received, and production is unlocked.
 *
 * The parent endpoint is SSRF-checked before any call. The handshake itself is
 * HTTPS with client credentials; subsequent calls are HMAC-signed with the
 * secret the handshake returns.
 */
class ChildOnboarding
{
    public function __construct(
        protected SsrfGuard $ssrf,
        protected NodeIdentity $identity,
        protected ProductionLock $lock,
        protected RootHostDetector $rootHost,
    ) {}

    /**
     * Lock production when this installation is an enterprise child (not the
     * root) that has no connected parent. Call after key activation / root-host
     * sync. Returns true when now locked.
     */
    public function lockIfUnconnectedChild(): bool
    {
        $status = $this->rootHost->detect();

        // Only meaningful once we know we are part of an enterprise (root resolved)
        // and we are NOT the root, with no connected parent.
        $isChild = $status->resolved() && ! $status->isRoot;

        if ($isChild && EnterpriseConnection::parent() === null) {
            $this->lock->lock();

            return true;
        }

        return false;
    }

    /**
     * Connect to the immediate parent. Validates the endpoint, performs the
     * handshake, stores the connection and unlocks production.
     *
     * @throws RuntimeException on an invalid endpoint or a rejected handshake
     */
    public function connect(string $parentEndpoint, string $clientId, string $clientSecret, ?User $actor = null): EnterpriseConnection
    {
        $parentEndpoint = rtrim(trim($parentEndpoint), '/');
        $this->ssrf->assertUrl($parentEndpoint); // throws on localhost/private/non-https/etc.

        $response = Http::asJson()
            ->timeout(15)
            ->withHeaders([
                'User-Agent' => 'LabelDesk-EnterpriseConnect/1.0',
                'X-Enterprise-Client-Id' => $clientId,
                'X-Enterprise-Client-Secret' => $clientSecret,
            ])
            ->post($parentEndpoint.'/enterprise/connect', [
                'child_domain' => $this->identity->domain(),
                'child_node_uuid' => $this->identity->uuid(),
            ]);

        if (! $response->successful()) {
            throw new RuntimeException($response->json('message') ?? 'The parent rejected the connection.');
        }

        $hmacSecret = (string) $response->json('hmac_secret');
        if ($hmacSecret === '') {
            throw new RuntimeException('The parent did not return a shared signing secret.');
        }

        $parentDomain = NodeIdentity::normalize((string) ($response->json('parent_domain') ?? parse_url($parentEndpoint, PHP_URL_HOST)));
        $depth = (int) ($response->json('depth') ?? 1);

        $connection = EnterpriseConnection::query()->updateOrCreate(
            ['direction' => EnterpriseConnection::TO_PARENT, 'remote_domain' => $parentDomain],
            [
                'remote_node_uuid' => $response->json('parent_node_uuid'),
                'parent_endpoint' => $parentEndpoint,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'hmac_secret' => $hmacSecret,
                'status' => 'connected',
                'depth' => $depth,
                'connected_at' => now(),
                'last_check_in_at' => now(),
                'revoked_at' => null,
            ],
        );

        // Record our place in the chain and release the production lock.
        if ($self = EnterpriseInstallation::selfNode()) {
            $self->update(['role' => 'leaf', 'depth' => $depth, 'root_domain' => $response->json('root_domain')]);
        }
        $this->lock->unlock();

        return $connection;
    }
}
