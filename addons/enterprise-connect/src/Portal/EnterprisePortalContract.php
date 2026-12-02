<?php

namespace LabelDesk\Addons\EnterpriseConnect\Portal;

/**
 * Talks to the licensing portal's enterprise endpoints. Separated behind an
 * interface so the root-host detector can be tested without a live portal and
 * so the implementation can degrade gracefully while the portal-side endpoints
 * (see docs/MUSICDESK_LICENSING_PORTAL_UPDATES.md) are still being built.
 */
interface EnterprisePortalContract
{
    /**
     * The registered enterprise root host for this installation's license, or
     * null when the portal cannot answer (endpoint absent, offline, or the
     * license has no enterprise root registered). Must never throw.
     */
    public function rootHost(): ?RootHostInfo;
}
