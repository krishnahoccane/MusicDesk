<?php

namespace LabelDesk\Addons\EnterpriseConnect\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;

/**
 * Parent side of the connection handshake. A child presents the client id +
 * secret the parent issued it (over HTTPS); on success the parent records the
 * child connection and returns the shared HMAC secret the two nodes will use to
 * sign subsequent requests, plus the child's depth and the enterprise root
 * domain.
 *
 * The credential is bound to one authorized domain: a request whose child_domain
 * does not match the credential's domain is refused, so a leaked credential
 * cannot be used from another host.
 */
class ConnectController
{
    public function __construct(
        protected CredentialService $credentials,
        protected NodeIdentity $identity,
    ) {}

    public function connect(Request $request): JsonResponse
    {
        $clientId = (string) $request->header('X-Enterprise-Client-Id');
        $clientSecret = (string) $request->header('X-Enterprise-Client-Secret');

        $credential = $this->credentials->verify($clientId, $clientSecret);
        if ($credential === null) {
            return response()->json(['message' => 'Invalid or revoked credentials.'], 401);
        }

        $childDomain = NodeIdentity::normalize((string) $request->input('child_domain'));
        if ($childDomain === '' || $childDomain !== $credential->authorized_domain) {
            return response()->json(['message' => 'This credential is not authorized for that domain.'], 403);
        }

        $self = EnterpriseInstallation::selfNode();
        $depth = ($self?->depth ?? 0) + 1;

        $connection = EnterpriseConnection::query()->updateOrCreate(
            ['direction' => EnterpriseConnection::FROM_CHILD, 'remote_domain' => $childDomain],
            [
                'remote_node_uuid' => $request->input('child_node_uuid'),
                'credential_id' => $credential->id,
                'status' => 'connected',
                'depth' => $depth,
                'connected_at' => now(),
                'last_check_in_at' => now(),
                'revoked_at' => null,
            ],
        );

        app(\LabelDesk\Addons\EnterpriseConnect\Services\EnterpriseAudit::class)
            ->log('connection.connected', __('Child :domain connected at depth :depth', ['domain' => $childDomain, 'depth' => $connection->depth]), $childDomain);

        return response()->json([
            'parent_domain' => $this->identity->domain(),
            'parent_node_uuid' => $this->identity->uuid(),
            'root_domain' => $self?->root_domain,
            'depth' => $connection->depth,
            'hmac_secret' => $credential->hmac_secret,
        ]);
    }
}
