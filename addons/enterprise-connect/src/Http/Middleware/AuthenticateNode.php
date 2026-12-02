<?php

namespace LabelDesk\Addons\EnterpriseConnect\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an inbound HMAC-signed node-to-node request. The shared secret
 * is keyed by the client id and is symmetric:
 *   - on a parent, the id maps to the credential it issued (child → parent);
 *   - on a child, the id maps to its parent connection (parent → child).
 * The signature, timestamp freshness and single-use nonce are all checked by the
 * RequestSigner; a revoked credential or connection is refused. On success the
 * resolved peer (domain, node uuid, shared secret) is attached to the request as
 * "enterprise_peer" for the controller, scoping every request to one chain.
 */
class AuthenticateNode
{
    public function __construct(protected RequestSigner $signer) {}

    public function handle(Request $request, Closure $next): Response
    {
        $clientId = (string) $request->header(RequestSigner::HEADER_CLIENT);
        $timestamp = (int) $request->header(RequestSigner::HEADER_TIMESTAMP);
        $nonce = (string) $request->header(RequestSigner::HEADER_NONCE);
        $signature = (string) $request->header(RequestSigner::HEADER_SIGNATURE);

        $peer = $this->resolve($clientId);
        if ($peer === null) {
            return response()->json(['message' => 'Unknown or revoked client.'], 401);
        }

        $ok = $this->signer->verify(
            $peer['secret'],
            $request->getMethod(),
            $request->getPathInfo(),
            $timestamp,
            $nonce,
            $request->getContent(),
            $signature,
        );

        if (! $ok) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $request->attributes->set('enterprise_peer', $peer);

        return $next($request);
    }

    /** @return array{secret: string, domain: string, node_uuid: ?string, source: string}|null */
    protected function resolve(string $clientId): ?array
    {
        if ($clientId === '') {
            return null;
        }

        $credential = EnterpriseCredential::query()->active()->where('client_id', $clientId)->first();
        if ($credential !== null) {
            $child = EnterpriseConnection::query()->children()->where('credential_id', $credential->id)->whereNull('revoked_at')->first();

            return [
                'secret' => $credential->hmac_secret,
                'domain' => $child?->remote_domain ?? $credential->authorized_domain,
                'node_uuid' => $child?->remote_node_uuid,
                'source' => 'child',
            ];
        }

        $parent = EnterpriseConnection::query()->toParent()->where('client_id', $clientId)->whereNull('revoked_at')->first();
        if ($parent !== null && $parent->hmac_secret) {
            return [
                'secret' => $parent->hmac_secret,
                'domain' => $parent->remote_domain,
                'node_uuid' => $parent->remote_node_uuid,
                'source' => 'parent',
            ];
        }

        return null;
    }
}
