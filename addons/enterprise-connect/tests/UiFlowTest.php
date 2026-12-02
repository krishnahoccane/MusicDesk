<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use LabelDesk\Addons\EnterpriseConnect\Livewire\ConnectToParent;
use LabelDesk\Addons\EnterpriseConnect\Livewire\ProfileCredentials;
use LabelDesk\Addons\EnterpriseConnect\Mail\CredentialOtpMail;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Services\ProductionLock;
use Livewire\Livewire;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

class UiFlowTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
        $this->admin = $this->makeUser(SystemRole::SuperAdmin, ['password' => \Illuminate\Support\Facades\Hash::make('secret-password-123')]);
    }

    public function test_profile_credentials_password_otp_and_issue_flow(): void
    {
        Mail::fake();
        $this->actingAs($this->admin);

        $component = Livewire::test(ProfileCredentials::class)
            ->set('password', 'wrong')
            ->call('startOtp')
            ->assertHasErrors('password')
            ->assertSet('step', 'password');

        $component->set('password', 'secret-password-123')->call('startOtp')->assertSet('step', 'otp');
        Mail::assertSent(CredentialOtpMail::class);

        $code = null;
        Mail::assertSent(CredentialOtpMail::class, function (CredentialOtpMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        $component->set('code', $code)
            ->set('authorized_domain', 'child.example.com')
            ->call('issue')
            ->assertSet('step', 'done');

        $this->assertNotNull($component->get('issuedSecret'));
        $cred = EnterpriseCredential::where('user_id', $this->admin->id)->first();
        $this->assertNotNull($cred);
        $this->assertSame('child.example.com', $cred->authorized_domain);

        // Rotate shows a new secret; revoke disables.
        $component->call('rotate', $cred->id)->assertSet('step', 'done');
        $component->call('revoke', $cred->id);
        $this->assertNotNull($cred->fresh()->revoked_at);
    }

    public function test_connect_page_connects_and_unlocks(): void
    {
        config(['app.url' => 'https://child.example.com']);
        EnterpriseInstallation::create(['node_uuid' => 'child-uuid', 'domain' => 'child.example.com', 'is_self' => true, 'depth' => 0]);
        app(ProductionLock::class)->lock();
        $this->actingAs($this->admin);

        Http::fake(['*/enterprise/connect' => Http::response([
            'parent_domain' => 'parent.example.com', 'parent_node_uuid' => 'p', 'root_domain' => 'parent.example.com',
            'depth' => 1, 'hmac_secret' => 'shared',
        ], 200)]);

        Livewire::test(ConnectToParent::class)
            ->set('parent_endpoint', 'https://8.8.8.8/api')
            ->set('client_id', 'EC-ABC')
            ->set('client_secret', 'client-secret-xyz')
            ->call('connect')
            ->assertHasNoErrors();

        $this->assertNotNull(EnterpriseConnection::parent());
        $this->assertFalse(app(ProductionLock::class)->locked());
    }

    public function test_connect_page_rejects_private_endpoint(): void
    {
        config(['app.url' => 'https://child.example.com']);
        $this->actingAs($this->admin);

        Livewire::test(ConnectToParent::class)
            ->set('parent_endpoint', 'https://10.0.0.5/api')
            ->set('client_id', 'EC-ABC')
            ->set('client_secret', 'client-secret-xyz')
            ->call('connect')
            ->assertHasErrors('parent_endpoint');
    }
}
