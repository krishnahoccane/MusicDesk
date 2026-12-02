<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Portal\EnterprisePortalContract;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;

/**
 * Decides whether THIS installation is the enterprise root host, with no manual
 * "I am the host" switch. The decision compares the installation's own
 * normalized canonical domain (from config('app.url'), NOT the HTTP Host header)
 * against the domain registered as the enterprise root for its license.
 *
 * Order of truth:
 *   1. The licensing portal (authoritative) — EnterprisePortalContract::rootHost().
 *   2. A locally-configured fallback root domain (enterprise-connect.root_host_fallback_domain),
 *      used only while the portal endpoint is unavailable.
 *   3. Unknown — treated as "not root, pending portal". Never guesses root = true.
 *
 * A node is the root only when its own domain equals the registered root domain
 * (and, when the portal answered, the portal's own is_root verdict agrees). This
 * is fail-closed: ambiguity never yields root privileges.
 */
class RootHostDetector
{
    public function __construct(
        protected NodeIdentity $identity,
        protected EnterprisePortalContract $portal,
    ) {}

    public function detect(): RootHostStatus
    {
        $self = $this->identity->domain();

        $info = $this->portal->rootHost();
        if ($info !== null) {
            $root = NodeIdentity::normalize($info->rootDomain);
            $isRoot = $root !== '' && $self === $root && $info->isRoot;

            return new RootHostStatus($isRoot, $self, $root !== '' ? $root : null, 'portal');
        }

        $fallback = NodeIdentity::normalize((string) config('enterprise-connect.root_host_fallback_domain', ''));
        if ($fallback !== '') {
            return new RootHostStatus($self === $fallback, $self, $fallback, 'fallback');
        }

        return new RootHostStatus(false, $self, null, 'unknown');
    }

    public function isRoot(): bool
    {
        return $this->detect()->isRoot;
    }

    /**
     * Record the detection onto this installation's self node, creating it if
     * needed. Returns the refreshed status.
     */
    public function sync(): RootHostStatus
    {
        $status = $this->detect();
        $uuid = $this->identity->uuid();

        if ($uuid === null) {
            return $status; // not installed yet; nothing stable to key on
        }

        EnterpriseInstallation::query()->updateOrCreate(
            ['node_uuid' => $uuid],
            [
                'domain' => $status->selfDomain,
                'is_self' => true,
                'is_root' => $status->isRoot,
                'role' => $status->isRoot ? 'root' : 'leaf',
                'depth' => $status->isRoot ? 0 : EnterpriseInstallation::selfNode()?->depth ?? 0,
                'root_domain' => $status->rootDomain,
                'root_source' => $status->source,
                'last_seen_at' => now(),
            ],
        );

        return $status;
    }
}
