<?php

namespace LabelDesk\Addons\EnterpriseConnect\Portal;

/**
 * The licensing portal's answer to "what is the registered enterprise root host
 * for my license, and am I it?". Immutable; carries the portal's own verdict so
 * the detector can cross-check it against the locally-derived domain.
 */
final class RootHostInfo
{
    public function __construct(
        public readonly string $rootDomain,
        public readonly bool $isRoot,
    ) {}
}
