<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use App\Models\User;
use App\Services\License\Data\ActivationContext;
use App\Services\License\LicenseActivationService;
use App\Services\License\LicenseService;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use RuntimeException;

/**
 * Secure host migration for an enterprise installation. Moving to a new domain
 * must keep the installation's hierarchy identity: the node_uuid is the
 * installation id, which does NOT change on a domain move, so the chain
 * relationships survive. The license-server side is the existing, audited
 * LicenseActivationService::transfer() (release old domain, activate new, roll
 * back on failure); this service wraps it, revalidates root-host status for the
 * new domain, and records the move in the self node.
 *
 * It never trusts the HTTP Host header: the new domain comes from the operator's
 * explicit input and is normalized with the license server's own rules.
 */
class HostMigration
{
    public function __construct(
        protected LicenseActivationService $activations,
        protected LicenseService $license,
        protected NodeIdentity $identity,
        protected RootHostDetector $rootHost,
    ) {}

    /**
     * @return RootHostStatus the recomputed status at the new domain
     *
     * @throws RuntimeException when there is no activation to transfer or the URL is invalid
     */
    public function migrate(string $newUrl, ?User $actor = null, ?string $ip = null): RootHostStatus
    {
        $newUrl = trim($newUrl);
        $host = parse_url($newUrl, PHP_URL_HOST);
        if ($host === null || $host === false || $host === '' || ! str_starts_with($newUrl, 'https://')) {
            throw new RuntimeException('The new host must be a valid https:// URL.');
        }

        $activation = $this->license->activation();
        if ($activation === null) {
            throw new RuntimeException('There is no active license to migrate.');
        }

        $installationId = (string) $this->identity->uuid();
        $current = ActivationContext::for((string) $activation->application_url, $installationId);

        // Release the old domain and activate the new one on the license server,
        // with automatic rollback on failure (core, audited).
        $this->activations->transfer($activation, $current, $newUrl, $actor, $ip);

        // Hierarchy identity preserved (node_uuid unchanged); refresh the self
        // node's domain and re-detect root-host for the new domain.
        $newDomain = ActivationContext::normalizeDomain($newUrl);
        if ($self = EnterpriseInstallation::selfNode()) {
            $self->update(['domain' => $newDomain, 'last_seen_at' => now()]);
        }

        return $this->rootHost->sync();
    }
}
