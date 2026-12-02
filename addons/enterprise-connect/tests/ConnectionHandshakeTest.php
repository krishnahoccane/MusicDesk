<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Services\ChildOnboarding;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\ProductionLock;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

/**
 * The connect handshake, from both ends:
 *  - the parent API verifies the issued credential (bound to the child's domain)
 *    and returns the shared HMAC secret + depth + root domain;
 *  - the child stores the connection (secrets encrypted) and unlocks production.
 */
class ConnectionHandshakeTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://parent.example.com']);
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
    }

    // -------- parent side (real HTTP route against this app) --------

    public function test_parent_connect_endpoint_authenticates_the_credential_and_binds_the_domain(): void
    {
        $user = $this->makeUser(\App\Enums\SystemRole::SuperAdmin);
        // The parent is at depth 0 (root) for this test.
        EnterpriseInstallation::create(['node_uuid' => 'parent-uuid', 'domain' => 'parent.example.com', 'is_self' => true, 'is_root' => true, 'role' => 'root', 'depth' => 0, 'root_domain' => 'parent.example.com']);

        $issued = app(CredentialService::class)->issue($user, 'https://child.example.com', 'Child');

        // Wrong secret → 401.
        $this->postJson('/api/enterprise/connect', ['child_domain' => 'child.example.com'], [
            'X-Enterprise-Client-Id' => $issued['client_id'],
            'X-Enterprise-Client-Secret' => 'nope',
        ])->assertStatus(401);

        // Right credential but wrong domain → 403 (credential is domain-bound).
        $this->postJson('/api/enterprise/connect', ['child_domain' => 'evil.example.com'], [
            'X-Enterprise-Client-Id' => $issued['client_id'],
            'X-Enterprise-Client-Secret' => $issued['client_secret'],
        ])->assertStatus(403);

        // Correct credential + domain → 200 with the shared secret and depth 1.
        $response = $this->postJson('/api/enterprise/connect', [
            'child_domain' => 'https://child.example.com',
            'child_node_uuid' => 'child-uuid',
        ], [
            'X-Enterprise-Client-Id' => $issued['client_id'],
            'X-Enterprise-Client-Secret' => $issued['client_secret'],
        ])->assertOk();

        $response->assertJson(['parent_domain' => 'parent.example.com', 'root_domain' => 'parent.example.com', 'depth' => 1, 'hmac_secret' => $issued['hmac_secret']]);

        $child = EnterpriseConnection::query()->children()->first();
        $this->assertSame('child.example.com', $child->remote_domain);
        $this->assertSame('connected', $child->status);
        $this->assertSame($issued['credential']->id, $child->credential_id);
    }

    // -------- child side (parent faked) --------

    public function test_child_connects_stores_encrypted_secrets_and_unlocks_production(): void
    {
        config(['app.url' => 'https://child.example.com']);
        EnterpriseInstallation::create(['node_uuid' => 'child-uuid', 'domain' => 'child.example.com', 'is_self' => true, 'is_root' => false, 'role' => 'leaf', 'depth' => 0]);
        app(ProductionLock::class)->lock();
        $this->assertTrue(app(ProductionLock::class)->locked());

        Http::fake([
            '*/enterprise/connect' => Http::response([
                'parent_domain' => 'parent.example.com',
                'parent_node_uuid' => 'parent-uuid',
                'root_domain' => 'parent.example.com',
                'depth' => 1,
                'hmac_secret' => 'shared-secret-xyz',
            ], 200),
        ]);

        // IP-literal endpoint so the SSRF guard passes without DNS; the parent's
        // real domain comes back in the (faked) handshake response.
        $connection = app(ChildOnboarding::class)->connect('https://8.8.8.8/api', 'EC-CLIENTID', 'client-secret');

        $this->assertSame('connected', $connection->status);
        $this->assertSame('parent.example.com', $connection->remote_domain);
        $this->assertSame('shared-secret-xyz', $connection->hmac_secret, 'hmac secret is decrypted via the model cast');
        $this->assertSame('client-secret', $connection->client_secret);
        $this->assertSame(1, $connection->depth);

        // Stored encrypted (raw column is not the plaintext).
        $raw = \DB::table('enterprise_connections')->where('id', $connection->id)->first();
        $this->assertNotSame('shared-secret-xyz', $raw->hmac_secret);
        $this->assertNotSame('client-secret', $raw->client_secret);

        // Production unlocked and our place in the chain recorded.
        $this->assertFalse(app(ProductionLock::class)->locked());
        $this->assertSame(1, EnterpriseInstallation::selfNode()->depth);
        $this->assertNotNull(EnterpriseConnection::parent());
    }

    public function test_child_refuses_to_connect_to_a_private_parent_endpoint(): void
    {
        config(['app.url' => 'https://child.example.com']);
        EnterpriseInstallation::create(['node_uuid' => 'child-uuid', 'domain' => 'child.example.com', 'is_self' => true, 'depth' => 0]);

        $this->expectExceptionMessage('not allowed');
        app(ChildOnboarding::class)->connect('https://169.254.169.254/api', 'EC-X', 'secret');
    }
}
