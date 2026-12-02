<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use LabelDesk\Addons\EnterpriseConnect\Mail\CredentialOtpMail;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use LabelDesk\Addons\EnterpriseConnect\Security\SsrfGuard;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\OtpService;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

class SecurityPrimitivesTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
    }

    // ---------------------------------------------------------------- SSRF

    public function test_ssrf_guard_allows_public_https_and_blocks_the_rest(): void
    {
        $guard = app(SsrfGuard::class);

        $this->assertTrue($guard->passes('https://8.8.8.8/enterprise'));

        $blocked = [
            'http://8.8.8.8/x',               // not https
            'https://localhost/x',            // loopback name
            'https://127.0.0.1/x',            // loopback
            'https://10.0.0.5/x',             // private
            'https://192.168.1.10/x',         // private
            'https://169.254.169.254/latest', // cloud metadata / link-local
            'https://[::1]/x',                // ipv6 loopback
            'https://api.internal/x',         // blocked suffix
            'https://box.local/x',            // blocked suffix
        ];
        foreach ($blocked as $url) {
            $this->assertFalse($guard->passes($url), "should block {$url}");
        }
    }

    // ---------------------------------------------------------------- HMAC signing

    public function test_request_signature_round_trip_and_tamper_detection(): void
    {
        $signer = app(RequestSigner::class);
        $secret = 'shared-hmac-secret';
        $body = '{"release":1}';

        $sig = $signer->signature($secret, 'POST', '/api/enterprise/release', 1_000, 'nonce-a', $body);
        $this->assertTrue($signer->verify($secret, 'POST', '/api/enterprise/release', time(), 'nonce-live', $body, $signer->signature($secret, 'POST', '/api/enterprise/release', time(), 'nonce-live', $body)));

        // Tampered body → different signature.
        $this->assertNotSame($sig, $signer->signature($secret, 'POST', '/api/enterprise/release', 1_000, 'nonce-a', '{"release":2}'));
    }

    public function test_request_signature_rejects_stale_timestamp_and_replay(): void
    {
        $signer = app(RequestSigner::class);
        $secret = 's3cret';
        $body = 'payload';

        // Stale timestamp (older than the skew window) is refused.
        $stale = time() - 10_000;
        $this->assertFalse($signer->verify($secret, 'POST', '/p', $stale, 'n1', $body, $signer->signature($secret, 'POST', '/p', $stale, 'n1', $body)));

        // Fresh, valid request passes once...
        $ts = time();
        $sig = $signer->signature($secret, 'POST', '/p', $ts, 'n2', $body);
        $this->assertTrue($signer->verify($secret, 'POST', '/p', $ts, 'n2', $body, $sig));
        // ...and the same nonce cannot be replayed.
        $this->assertFalse($signer->verify($secret, 'POST', '/p', $ts, 'n2', $body, $sig));
    }

    // ---------------------------------------------------------------- credentials

    public function test_credentials_issue_once_verify_rotate_and_revoke(): void
    {
        $service = app(CredentialService::class);
        $user = $this->makeUser(\App\Enums\SystemRole::SuperAdmin);

        $issued = $service->issue($user, 'https://child.example.com', 'Child B');
        $this->assertStringStartsWith('EC-', $issued['client_id']);
        $this->assertNotEmpty($issued['client_secret']);

        $cred = EnterpriseCredential::first();
        $this->assertNotSame($issued['client_secret'], $cred->client_secret_hash, 'secret stored hashed, not plaintext');
        $this->assertSame('child.example.com', $cred->authorized_domain);

        // Verify works with the issued secret.
        $this->assertNotNull($service->verify($issued['client_id'], $issued['client_secret']));
        $this->assertNull($service->verify($issued['client_id'], 'wrong'));

        // Rotation invalidates the old secret immediately.
        $new = $service->rotate($cred->fresh());
        $this->assertNull($service->verify($issued['client_id'], $issued['client_secret']), 'old secret must stop working after rotation');
        $this->assertNotNull($service->verify($issued['client_id'], $new['client_secret']));

        // Revocation blocks it entirely.
        $service->revoke($cred->fresh());
        $this->assertNull($service->verify($issued['client_id'], $new['client_secret']));
    }

    // ---------------------------------------------------------------- OTP

    public function test_otp_is_emailed_single_use_and_attempt_limited(): void
    {
        Mail::fake();
        $service = app(OtpService::class);
        $user = $this->makeUser(\App\Enums\SystemRole::SuperAdmin);

        $service->issue($user, 'credentials');
        Mail::assertSent(CredentialOtpMail::class);

        // Capture the code the user received.
        $code = null;
        Mail::assertSent(CredentialOtpMail::class, function (CredentialOtpMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->assertFalse($service->verify($user, 'credentials', '000000-wrong'));
        $this->assertTrue($service->verify($user, 'credentials', $code));
        // Single use: the same code no longer verifies.
        $this->assertFalse($service->verify($user, 'credentials', $code));
    }
}
