<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

/**
 * The outcome of root-host detection for this installation.
 *
 * source:
 *   portal   — the licensing portal answered (authoritative).
 *   fallback — the portal could not answer; a locally-configured root domain was used.
 *   unknown  — neither available; treated as "not root, pending portal".
 */
final class RootHostStatus
{
    public function __construct(
        public readonly bool $isRoot,
        public readonly string $selfDomain,
        public readonly ?string $rootDomain,
        public readonly string $source,
    ) {}

    public function resolved(): bool
    {
        return $this->source !== 'unknown' && $this->rootDomain !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'is_root' => $this->isRoot,
            'self_domain' => $this->selfDomain,
            'root_domain' => $this->rootDomain,
            'source' => $this->source,
        ];
    }
}
