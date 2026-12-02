<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Services\Installation\InstallationState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Portal\EnterprisePortalContract;
use LabelDesk\Addons\EnterpriseConnect\Portal\RootHostInfo;
use LabelDesk\Addons\EnterpriseConnect\Services\RootHostDetector;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

/**
 * Phase 1 — root-host auto-detection. The installation is the root only when its
 * own normalized canonical domain matches the registered root domain, decided
 * from the portal first and a local fallback second, and never from the HTTP
 * Host header. Fail-closed: ambiguity never grants root.
 */
class RootHostDetectionTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
        config(['app.url' => 'https://label.example.com']);
    }

    /** A fixed-identity node and a scripted portal answer. */
    protected function detector(?RootHostInfo $portalAnswer, string $selfDomain = 'label.example.com', ?string $uuid = 'self-node-uuid'): RootHostDetector
    {
        $identity = new class(app(InstallationState::class), $selfDomain, $uuid) extends NodeIdentity
        {
            public function __construct($state, private string $dom, private ?string $id)
            {
                parent::__construct($state);
            }

            public function domain(): string
            {
                return $this->dom;
            }

            public function uuid(): ?string
            {
                return $this->id;
            }
        };

        $portal = new class($portalAnswer) implements EnterprisePortalContract
        {
            public function __construct(private ?RootHostInfo $answer) {}

            public function rootHost(): ?RootHostInfo
            {
                return $this->answer;
            }
        };

        return new RootHostDetector($identity, $portal);
    }

    public function test_portal_confirms_this_node_is_root(): void
    {
        $status = $this->detector(new RootHostInfo('label.example.com', true))->detect();

        $this->assertTrue($status->isRoot);
        $this->assertSame('portal', $status->source);
        $this->assertSame('label.example.com', $status->rootDomain);
        $this->assertTrue($status->resolved());
    }

    public function test_portal_says_a_different_domain_is_root(): void
    {
        $status = $this->detector(new RootHostInfo('root.example.com', false))->detect();

        $this->assertFalse($status->isRoot);
        $this->assertSame('portal', $status->source);
        $this->assertSame('root.example.com', $status->rootDomain);
    }

    public function test_fail_closed_when_portal_claims_root_but_domains_differ(): void
    {
        // Portal (mis)reports is_root=true for a domain that is NOT ours.
        $status = $this->detector(new RootHostInfo('root.example.com', true))->detect();

        $this->assertFalse($status->isRoot, 'root must require the registered domain to equal our own domain');
    }

    public function test_falls_back_to_local_root_domain_when_portal_silent(): void
    {
        config(['enterprise-connect.root_host_fallback_domain' => 'https://LABEL.example.com/']);

        $status = $this->detector(null)->detect();

        $this->assertTrue($status->isRoot);
        $this->assertSame('fallback', $status->source);
        $this->assertSame('label.example.com', $status->rootDomain);
    }

    public function test_unknown_when_neither_portal_nor_fallback_available(): void
    {
        config(['enterprise-connect.root_host_fallback_domain' => '']);

        $status = $this->detector(null)->detect();

        $this->assertFalse($status->isRoot);
        $this->assertSame('unknown', $status->source);
        $this->assertNull($status->rootDomain);
        $this->assertFalse($status->resolved());
    }

    public function test_host_header_never_authorizes_root(): void
    {
        // Our canonical domain is a non-root child, but a request arrives with a
        // spoofed Host matching the root domain. Detection must ignore the Host.
        config(['enterprise-connect.root_host_fallback_domain' => 'root.example.com']);
        $detector = $this->detector(null, selfDomain: 'child.example.com');

        $this->assertFalse($detector->detect()->isRoot);

        $identity = app(NodeIdentity::class);
        $this->assertFalse($identity->hostMatchesCanonical('root.example.com'));
    }

    public function test_sync_persists_detection_to_self_node(): void
    {
        config(['enterprise-connect.root_host_fallback_domain' => 'label.example.com']);

        $status = $this->detector(null)->sync();

        $this->assertTrue($status->isRoot);
        $self = EnterpriseInstallation::selfNode();
        $this->assertNotNull($self);
        $this->assertSame('self-node-uuid', $self->node_uuid);
        $this->assertTrue($self->is_root);
        $this->assertSame('root', $self->role);
        $this->assertSame('fallback', $self->root_source);
        $this->assertSame(0, $self->depth);
    }
}
