<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Plugins\PluginRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

/**
 * Phase 0 smoke test: the add-on installs, activates and boots cleanly, and
 * registers its enterprise permissions. Each later phase adds its own tests.
 */
class ScaffoldTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    public function test_addon_installs_activates_and_registers_permissions(): void
    {
        $this->activateLicense();
        $plugin = $this->installAddon(base_path('addons/enterprise-connect'));

        $this->assertSame('enterprise-connect', $plugin->slug);
        $this->assertSame('enterprise_connect', $plugin->addon);
        $this->assertSame('1.0.0', $plugin->version);
        $this->assertTrue((bool) $plugin->active);

        $groups = app(PluginRegistry::class)->permissionGroups;
        $this->assertArrayHasKey('enterprise_connect', $groups);
        $this->assertSame('Enterprise Connect', $groups['enterprise_connect']['label']);

        foreach (['enterprise.view', 'enterprise.manage', 'enterprise.approve', 'enterprise.credentials'] as $perm) {
            $this->assertArrayHasKey($perm, $groups['enterprise_connect']['permissions']);
        }
    }
}
