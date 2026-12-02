<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseOverview;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseWebhooks;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseAuditLog;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookEndpoint;
use LabelDesk\Addons\EnterpriseConnect\Services\Qc\QcPropagator;
use Livewire\Livewire;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

class AdminUiTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
        $this->admin = $this->makeUser(SystemRole::SuperAdmin);
        EnterpriseInstallation::query()->create([
            'node_uuid' => (string) \Illuminate\Support\Str::uuid(), 'domain' => 'me.example.com',
            'role' => 'leaf', 'is_self' => true, 'depth' => 1,
        ]);
    }

    public function test_overview_renders_for_an_authorized_user(): void
    {
        $this->actingAs($this->admin)->get(route('enterprise.overview'))->assertOk()->assertSee('Enterprise');
    }

    public function test_admin_pages_are_forbidden_without_permission(): void
    {
        $viewer = $this->makeUser(SystemRole::Artist); // no enterprise.* abilities
        $this->actingAs($viewer)->get(route('enterprise.overview'))->assertForbidden();
        $this->actingAs($viewer)->get(route('enterprise.webhooks'))->assertForbidden();
        $this->actingAs($viewer)->get(route('enterprise.audit'))->assertForbidden();
    }

    public function test_qc_toggle_persists_and_is_audited(): void
    {
        $this->assertTrue(app(QcPropagator::class)->tierQcEnabled()); // default on

        Livewire::actingAs($this->admin)->test(EnterpriseOverview::class)
            ->assertSet('qcEnabled', true)
            ->call('toggleQc')
            ->assertSet('qcEnabled', false);

        $this->assertFalse(app(QcPropagator::class)->tierQcEnabled());
        $this->assertSame(1, EnterpriseAuditLog::query()->where('action', 'qc.config')->count());
    }

    public function test_webhook_endpoint_can_be_added_and_removed(): void
    {
        $component = Livewire::actingAs($this->admin)->test(EnterpriseWebhooks::class)
            ->set('url', 'https://8.8.8.8/hook')
            ->set('events', 'release.forwarded, qc.rejected')
            ->call('add')
            ->assertSet('newSecret', fn ($s) => is_string($s) && strlen($s) >= 40); // shown once

        $endpoint = EnterpriseWebhookEndpoint::query()->firstOrFail();
        $this->assertSame(['release.forwarded', 'qc.rejected'], $endpoint->events);
        $this->assertTrue($endpoint->active);
        $this->assertSame(1, EnterpriseAuditLog::query()->where('action', 'webhook.created')->count());

        $component->call('delete', $endpoint->id);
        $this->assertSame(0, EnterpriseWebhookEndpoint::query()->count());
    }

    public function test_webhook_endpoint_rejects_an_unsafe_url(): void
    {
        Livewire::actingAs($this->admin)->test(EnterpriseWebhooks::class)
            ->set('url', 'https://127.0.0.1/hook')
            ->call('add')
            ->assertHasErrors('url');

        $this->assertSame(0, EnterpriseWebhookEndpoint::query()->count());
    }
}
