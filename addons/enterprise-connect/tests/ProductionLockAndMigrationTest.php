<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Plugins\PluginRegistry;
use App\Services\License\LicenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Services\HostMigration;
use LabelDesk\Addons\EnterpriseConnect\Services\ProductionLock;
use LabelDesk\Addons\EnterpriseConnect\Services\RootHostDetector;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

/**
 * Phase 1 completion: the unconnected-child production lock (via the core
 * write-guard hook) and secure host migration (hierarchy identity preserved,
 * root-host re-detected at the new domain).
 */
class ProductionLockAndMigrationTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://label.example.com']);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
    }

    public function test_production_lock_blocks_writes_until_unlocked(): void
    {
        $license = app(LicenseService::class);
        $lock = app(ProductionLock::class);

        $this->assertTrue($license->allowsWrites(), 'an active license allows writes before any enterprise lock');
        $this->assertNull($license->writeBlock());

        $lock->lock();

        $this->assertFalse($license->allowsWrites(), 'a locked child must block writes');
        $block = $license->writeBlock();
        $this->assertIsArray($block);
        $this->assertNotEmpty($block['message']);
        $this->assertSame(ProductionLock::CONNECT_ROUTE, $block['route']);

        // The core registry hook is what carries the block.
        $this->assertNotNull(app(PluginRegistry::class)->writeBlock());

        $lock->unlock();
        $this->assertTrue($license->allowsWrites(), 'connecting (unlock) restores writes');
    }

    public function test_host_migration_preserves_identity_and_redetects_root(): void
    {
        config(['enterprise-connect.root_host_fallback_domain' => 'label.example.com']);

        // Before: this node is the root at its current domain.
        $before = app(RootHostDetector::class)->sync();
        $this->assertTrue($before->isRoot);
        $selfUuid = EnterpriseInstallation::selfNode()->node_uuid;

        // Migrate to a new domain.
        $after = app(HostMigration::class)->migrate('https://newlabel.example.com');

        $self = EnterpriseInstallation::selfNode();
        $this->assertSame($selfUuid, $self->node_uuid, 'hierarchy identity (node_uuid) survives a host move');
        $this->assertSame('newlabel.example.com', $self->domain);

        // Root-host re-evaluated at the new domain: no longer matches the old root domain.
        $this->assertFalse($after->isRoot, 'root status is re-detected against the new domain, not assumed');
        $this->assertSame('newlabel.example.com', $after->selfDomain);
    }

    public function test_host_migration_rejects_non_https(): void
    {
        $this->expectExceptionMessage('https');
        app(HostMigration::class)->migrate('http://insecure.example.com');
    }
}
