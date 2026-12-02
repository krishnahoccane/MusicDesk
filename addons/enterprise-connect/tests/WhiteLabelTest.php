<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Enums\SystemRole;
use App\Models\User;
use App\Services\Installation\InstallationState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseDomain;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseUserSetting;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWhitelabelRequest;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\WhiteLabelService;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

class WhiteLabelTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected User $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
        $this->subject = $this->makeUser(SystemRole::LabelManager, ['name' => 'Label B owner']);
    }

    protected function selfUuid(): string
    {
        return (string) app(InstallationState::class)->installationId();
    }

    public function test_root_authorizes_whitelabel_locally(): void
    {
        config(['app.url' => 'https://root.example.com', 'enterprise-connect.root_host_fallback_domain' => 'root.example.com']);
        // The installation's canonical domain is the licensed activation URL.
        \App\Models\LicenseActivation::query()->latest('id')->first()->update(['application_url' => 'https://root.example.com', 'domain' => 'root.example.com']);

        $setting = app(WhiteLabelService::class)->saveSettings($this->subject, [
            'whitelabel_enabled' => true,
            'whitelabel_domain' => 'brand.example.com',
        ]);

        $this->assertTrue($setting->approved_by_root, 'the root authorizes its own white-label immediately');
        $this->assertTrue(EnterpriseDomain::isAuthorized('brand.example.com'));
    }

    public function test_child_raises_pending_request_and_forwards_upstream(): void
    {
        config(['app.url' => 'https://child.example.com', 'enterprise-connect.root_host_fallback_domain' => 'root.example.com']);
        EnterpriseConnection::create([
            'direction' => EnterpriseConnection::TO_PARENT, 'remote_domain' => 'parent.example.com',
            'parent_endpoint' => 'https://8.8.8.8/api', 'client_id' => 'EC-CHILD', 'hmac_secret' => 'shared', 'status' => 'connected', 'connected_at' => now(),
        ]);
        Http::fake(['*/enterprise/whitelabel/request' => Http::response(['accepted' => true], 200)]);

        $setting = app(WhiteLabelService::class)->saveSettings($this->subject, [
            'whitelabel_enabled' => true,
            'whitelabel_domain' => 'brand.example.com',
        ]);

        $this->assertFalse($setting->approved_by_root, 'a child must not self-authorize');
        $this->assertSame(1, EnterpriseWhitelabelRequest::pending()->count());

        Http::assertSent(function (\Illuminate\Http\Client\Request $req) {
            return str_contains($req->url(), '/enterprise/whitelabel/request')
                && $req->hasHeader(RequestSigner::HEADER_SIGNATURE)
                && $req->hasHeader(RequestSigner::HEADER_CLIENT);
        });
    }

    public function test_loop_guard_drops_a_request_that_already_visited_this_node(): void
    {
        config(['app.url' => 'https://mid.example.com', 'enterprise-connect.root_host_fallback_domain' => 'root.example.com']);

        $payload = [
            'request_uuid' => 'uuid-1', 'requested_domain' => 'brand.example.com',
            'origin_node_uuid' => 'origin', 'origin_domain' => 'leaf.example.com',
            'hop_path' => ['origin', $this->selfUuid()], // we are already in the path
        ];

        $this->assertNull(app(WhiteLabelService::class)->receiveRequest($payload, 'leaf.example.com'));
        $this->assertSame(0, EnterpriseWhitelabelRequest::count());
    }

    public function test_decision_is_applied_at_the_origin(): void
    {
        config(['app.url' => 'https://child.example.com', 'enterprise-connect.root_host_fallback_domain' => 'root.example.com']);

        $setting = EnterpriseUserSetting::create([
            'user_id' => $this->subject->id, 'whitelabel_enabled' => true, 'whitelabel_domain' => 'brand.example.com',
        ]);
        EnterpriseWhitelabelRequest::create([
            'request_uuid' => 'uuid-2', 'user_id' => $this->subject->id, 'requested_domain' => 'brand.example.com',
            'origin_node_uuid' => $this->selfUuid(), 'origin_domain' => 'child.example.com', 'status' => 'pending',
        ]);

        app(WhiteLabelService::class)->receiveDecision(['request_uuid' => 'uuid-2', 'status' => 'approved', 'decided_by' => 'root']);

        $this->assertTrue($setting->fresh()->approved_by_root);
        $this->assertTrue(EnterpriseDomain::isAuthorized('brand.example.com'));
    }

    public function test_inbound_request_endpoint_requires_a_valid_signature(): void
    {
        config(['app.url' => 'https://parent.example.com', 'enterprise-connect.root_host_fallback_domain' => 'parent.example.com']);

        // Parent issues a credential to a child and records the child connection.
        $issued = app(CredentialService::class)->issue($this->subject, 'child.example.com', 'Child');
        $credential = EnterpriseCredential::first();
        EnterpriseConnection::create([
            'direction' => EnterpriseConnection::FROM_CHILD, 'remote_domain' => 'child.example.com',
            'credential_id' => $credential->id, 'status' => 'connected', 'connected_at' => now(),
        ]);

        $body = json_encode(['request_uuid' => 'uuid-3', 'requested_domain' => 'brand.example.com', 'origin_domain' => 'child.example.com', 'hop_path' => ['child']], JSON_UNESCAPED_SLASHES);

        // Unsigned → 401.
        $this->call('POST', '/api/enterprise/whitelabel/request', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(401);

        // Correctly signed → 200, stored.
        $signer = app(RequestSigner::class);
        $headers = $signer->headers($issued['hmac_secret'], 'POST', '/api/enterprise/whitelabel/request', $body, $issued['client_id']);
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.str_replace('-', '_', strtoupper($k))] = $v;
        }

        $this->call('POST', '/api/enterprise/whitelabel/request', [], [], [], $server, $body)->assertOk();
        $this->assertDatabaseHas('enterprise_whitelabel_requests', ['request_uuid' => 'uuid-3', 'received_from_domain' => 'child.example.com']);
    }
}
