<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use App\Services\SettingsService;

/**
 * A child installation must not operate in production until it is connected to
 * its parent. While locked, data-changing requests are blocked through the core
 * write-guard hook (LicenseService::allowsWrites()), exactly like the license
 * restricted mode — the installation stays readable and the enterprise
 * connection page stays reachable so the operator can connect.
 *
 * The lock is engaged when a child installation is detected during onboarding
 * (Phase 2) and released the moment "Connect to Parent" succeeds. The state is a
 * single setting so it survives requests and is cheap to read on every write.
 */
class ProductionLock
{
    public const SETTING = 'enterprise.production_locked';

    public const CONNECT_ROUTE = 'settings.enterprise.connect';

    public function __construct(protected SettingsService $settings) {}

    public function locked(): bool
    {
        return (bool) $this->settings->get(self::SETTING, false);
    }

    public function lock(): void
    {
        $this->settings->set(self::SETTING, true, 'bool');
    }

    public function unlock(): void
    {
        $this->settings->set(self::SETTING, false, 'bool');
    }

    /**
     * The write-guard reason, consumed by PluginRegistry::writeBlock(). Points at
     * the enterprise connection page; the core middleware falls back to the
     * license page if that route is not registered.
     *
     * @return array{message: string, route?: string}|null
     */
    public function reason(): ?array
    {
        if (! $this->locked()) {
            return null;
        }

        return [
            'message' => __('This installation is part of an enterprise and must be connected to its parent before releases can be changed.'),
            'route' => self::CONNECT_ROUTE,
        ];
    }
}
