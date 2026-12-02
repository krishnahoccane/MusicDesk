<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Enums\SystemRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\Media\MediaReceiver;
use LabelDesk\Addons\EnterpriseConnect\Services\Release\ReleaseMirror;
use RuntimeException;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

class ReleasePropagationTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));
    }

    protected function samplePayload(): array
    {
        return [
            'title' => 'Glass City', 'type' => 'single', 'upc' => '1941570109481',
            'c_line' => '2026 Test', 'p_line' => '2026 Test', 'release_date' => '2026-12-24',
            'genre' => 'Pop', 'language' => ['code' => 'en', 'name' => 'English'],
            'artists' => [['name' => 'Nova Lights', 'role' => 'primary']],
            'tracks' => [[
                'title' => 'Glass City', 'isrc' => 'US: replaced below', 'duration_seconds' => 180,
                'artists' => [['name' => 'Nova Lights', 'role' => 'primary']],
                'credits' => [['name' => 'A Writer', 'role' => 'composer', 'share' => null]],
            ]],
        ];
    }

    public function test_mirror_preserves_identifiers_and_records_provenance(): void
    {
        $payload = $this->samplePayload();
        $payload['tracks'][0]['isrc'] = 'USABC2612345';

        $result = app(ReleaseMirror::class)->apply($payload, [
            'via_domain' => 'child.example.com',
            'origin_node_uuid' => 'child-uuid',
            'origin_domain' => 'child.example.com',
            'origin_release_id' => 42,
            'submitted_by_name' => 'Child Operator',
        ]);

        $release = $result['release'];
        $this->assertSame('1941570109481', $release->upc, 'UPC minted at origin is preserved');
        $this->assertSame('USABC2612345', $release->tracks()->first()->isrc, 'ISRC minted at origin is preserved');

        $mapping = EnterpriseReleaseMapping::forRelease($release->id);
        $this->assertSame('child.example.com', $mapping->via_domain);
        $this->assertSame(42, $mapping->origin_release_id);
        $this->assertStringContainsString('via https://child.example.com', $mapping->submittedByLabel());

        // Idempotent: re-applying the same origin updates, does not duplicate.
        app(ReleaseMirror::class)->apply($payload, ['via_domain' => 'child.example.com', 'origin_node_uuid' => 'child-uuid', 'origin_domain' => 'child.example.com', 'origin_release_id' => 42, 'submitted_by_name' => 'Child Operator']);
        $this->assertSame(1, EnterpriseReleaseMapping::where('origin_release_id', 42)->count());
        $this->assertSame(1, \App\Models\Release::count());
    }

    public function test_media_receiver_verifies_integrity_mime_and_size(): void
    {
        $receiver = app(MediaReceiver::class);
        $wav = "RIFF\x24\x00\x00\x00WAVEfmt the-master-audio-bytes-0123456789";
        $sha = hash('sha256', $wav);

        // Happy path.
        $receiver->init('transfer-aaaa1111', $sha, strlen($wav), 'audio/wav', 'audio');
        $receiver->chunk('transfer-aaaa1111', 0, base64_encode($wav), hash('sha256', $wav));
        $path = $receiver->complete('transfer-aaaa1111');
        $this->assertSame($sha, hash_file('sha256', $path));

        // Tampered chunk is rejected.
        $receiver->init('transfer-bbbb2222', $sha, strlen($wav), 'audio/wav', 'audio');
        $this->expectException(RuntimeException::class);
        $receiver->chunk('transfer-bbbb2222', 0, base64_encode($wav.'x'), hash('sha256', $wav));
    }

    public function test_media_receiver_rejects_oversize_and_bad_mime(): void
    {
        $receiver = app(MediaReceiver::class);

        // Declared size over the cap.
        try {
            $receiver->init('transfer-cccc3333', str_repeat('a', 64), 1024 * 1024 * 1024 * 4, 'audio/wav', 'audio');
            $this->fail('oversize should be rejected');
        } catch (RuntimeException $e) {
            $this->assertStringContainsStringIgnoringCase('range', $e->getMessage());
        }

        // Disallowed MIME.
        $this->expectException(RuntimeException::class);
        $receiver->init('transfer-dddd4444', str_repeat('a', 64), 100, 'application/x-msdownload', 'audio');
    }

    public function test_submit_endpoint_mirrors_a_release_from_a_child(): void
    {
        config(['app.url' => 'https://parent.example.com']);
        $user = $this->makeUser(SystemRole::SuperAdmin);
        $issued = app(CredentialService::class)->issue($user, 'child.example.com', 'Child');
        $credential = EnterpriseCredential::first();
        EnterpriseConnection::create(['direction' => EnterpriseConnection::FROM_CHILD, 'remote_domain' => 'child.example.com', 'credential_id' => $credential->id, 'status' => 'connected', 'connected_at' => now()]);

        $payload = $this->samplePayload();
        $payload['tracks'][0]['isrc'] = 'USXYZ2698765';
        $body = json_encode(['release' => $payload, 'origin_node_uuid' => 'child-uuid', 'origin_domain' => 'child.example.com', 'origin_release_id' => 7, 'submitted_by_name' => 'Op'], JSON_UNESCAPED_SLASHES);

        $signer = app(RequestSigner::class);
        $headers = $signer->headers($issued['hmac_secret'], 'POST', '/api/enterprise/release/submit', $body, $issued['client_id']);
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.str_replace('-', '_', strtoupper($k))] = $v;
        }

        $response = $this->call('POST', '/api/enterprise/release/submit', [], [], [], $server, $body)->assertOk();
        $this->assertSame('1941570109481', \App\Models\Release::first()->upc);
        $this->assertSame('child.example.com', EnterpriseReleaseMapping::first()->via_domain);
        $response->assertJsonStructure(['upstream_release_id', 'tracks']);
    }
}
