<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use LabelDesk\Addons\EnterpriseConnect\Security\SsrfGuard;
use RuntimeException;

/**
 * Signed node-to-node transport. Every message is HMAC-signed with the shared
 * secret of the relevant connection and sent over SSRF-checked HTTPS.
 *
 *  - toParent(): child → its immediate parent, using the parent connection's
 *    endpoint and shared secret. This is the single up-the-chain path for
 *    releases, metadata, takedowns, QC decisions and white-label requests.
 *  - toChild(): parent → a connected child, reached at the child's own domain,
 *    using the credential's shared secret. This is the down-the-chain path for
 *    approvals, rejections and reverts.
 *
 * Only the immediate neighbour is ever contacted; multi-tier reach is achieved by
 * each node forwarding on receipt, never by contacting a distant node directly.
 */
class NodeTransport
{
    public function __construct(
        protected RequestSigner $signer,
        protected SsrfGuard $ssrf,
    ) {}

    public function hasParent(): bool
    {
        return EnterpriseConnection::parent() !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws RuntimeException when there is no connected parent or the endpoint is unsafe
     */
    public function toParent(string $path, array $payload): Response
    {
        $parent = EnterpriseConnection::parent();
        if ($parent === null || ! $parent->parent_endpoint || ! $parent->hmac_secret) {
            throw new RuntimeException('No connected parent to forward to.');
        }

        return $this->send((string) $parent->parent_endpoint, (string) $parent->client_id, (string) $parent->hmac_secret, $path, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws RuntimeException
     */
    public function toChild(EnterpriseConnection $child, string $path, array $payload): Response
    {
        if ($child->direction !== EnterpriseConnection::FROM_CHILD || $child->revoked_at !== null) {
            throw new RuntimeException('Not a connected child.');
        }

        $credential = $child->credential;
        if (! $credential instanceof EnterpriseCredential || ! $credential->isActive()) {
            throw new RuntimeException('The child credential is revoked.');
        }

        $endpoint = 'https://'.$child->remote_domain.'/api';

        return $this->send($endpoint, $credential->client_id, $credential->hmac_secret, $path, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function send(string $base, string $clientId, string $secret, string $path, array $payload): Response
    {
        $base = rtrim($base, '/');
        $url = $base.'/enterprise/'.ltrim($path, '/');
        $this->ssrf->assertUrl($url); // re-check at send time (DNS rebinding)

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $requestPath = parse_url($url, PHP_URL_PATH) ?: '/';
        $headers = $this->signer->headers($secret, 'POST', $requestPath, (string) $body, $clientId);

        return Http::withHeaders($headers + ['User-Agent' => 'LabelDesk-EnterpriseConnect/1.0'])
            ->withBody((string) $body, 'application/json')
            ->timeout(20)
            ->post($url);
    }
}
