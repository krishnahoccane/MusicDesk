<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookDelivery;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookEndpoint;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookEvent;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use LabelDesk\Addons\EnterpriseConnect\Security\WebhookSigner;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\Webhooks\WebhookDispatcher;
use LabelDesk\Addons\EnterpriseConnect\Services\Webhooks\WebhookEmitter;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

class WebhookTest extends TestCase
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
    }

    protected function endpoint(array $overrides = []): EnterpriseWebhookEndpoint
    {
        return EnterpriseWebhookEndpoint::query()->create(array_merge([
            'url' => 'https://8.8.8.8/hook',
            'secret' => 'endpoint-signing-secret',
            'events' => null,
            'active' => true,
        ], $overrides));
    }

    // ------------------------------------------------------------ emitter

    public function test_emit_fans_out_one_delivery_per_subscribed_endpoint(): void
    {
        $this->endpoint();                                   // all events
        $this->endpoint(['events' => ['release.forwarded']]); // only this type
        $this->endpoint(['events' => ['qc.rejected']]);       // not this type

        $event = app(WebhookEmitter::class)->emit('release.forwarded', ['release_id' => 1]);

        $this->assertSame(2, EnterpriseWebhookDelivery::query()->where('event_id', $event->id)->count());
        $this->assertSame(1, $event->sequence);
        $this->assertFalse($event->received);
    }

    public function test_sequence_is_monotonic_for_ordering(): void
    {
        $this->endpoint();
        $a = app(WebhookEmitter::class)->emit('a', []);
        $b = app(WebhookEmitter::class)->emit('b', []);
        $c = app(WebhookEmitter::class)->emit('c', []);

        $this->assertSame([1, 2, 3], [$a->sequence, $b->sequence, $c->sequence]);
    }

    public function test_ingest_is_idempotent_and_never_re_delivered(): void
    {
        $this->endpoint();
        $uuid = (string) Str::uuid();

        $first = app(WebhookEmitter::class)->ingest($uuid, 'release.forwarded', ['x' => 1], 'child.example.com');
        $second = app(WebhookEmitter::class)->ingest($uuid, 'release.forwarded', ['x' => 1], 'child.example.com');

        $this->assertSame($first->id, $second->id, 'a replayed event_id is a no-op');
        $this->assertSame(1, EnterpriseWebhookEvent::query()->count());
        $this->assertTrue($first->received);
        // A received event is never fanned out again (loop prevention).
        $this->assertSame(0, EnterpriseWebhookDelivery::query()->count());
    }

    // ------------------------------------------------------------ dispatcher

    public function test_dispatcher_signs_and_delivers_in_sequence_order(): void
    {
        $endpoint = $this->endpoint();
        Http::fake(['*' => Http::response('', 200)]);

        app(WebhookEmitter::class)->emit('first', ['n' => 1]);
        app(WebhookEmitter::class)->emit('second', ['n' => 2]);

        $attempted = app(WebhookDispatcher::class)->runDue();
        $this->assertSame(2, $attempted);

        $this->assertSame(2, EnterpriseWebhookDelivery::query()->where('status', EnterpriseWebhookDelivery::DELIVERED)->count());

        // The signature header verifies against the endpoint secret, and the delivered order matches sequence.
        $signer = app(WebhookSigner::class);
        $seen = [];
        Http::assertSentInOrder([
            function ($request) use ($signer, &$seen) {
                $seen[] = $request;
                $ts = (int) $request->header(WebhookSigner::HEADER_TIMESTAMP)[0];
                $sig = $request->header(WebhookSigner::HEADER_SIGNATURE)[0];

                return $signer->verify('endpoint-signing-secret', $ts, $request->body(), $sig)
                    && str_contains($request->body(), '"type":"first"');
            },
            fn ($request) => str_contains($request->body(), '"type":"second"'),
        ]);
    }

    public function test_failed_delivery_is_retried_on_backoff_then_marked_dead(): void
    {
        config(['enterprise-connect.webhook_retry_backoff' => [60, 300], 'enterprise-connect.webhook_max_attempts' => 3]);
        $this->endpoint();
        Http::fake(['*' => Http::response('nope', 500)]);

        app(WebhookEmitter::class)->emit('release.forwarded', []);

        // Attempt 1 → failed, scheduled ~60s out.
        app(WebhookDispatcher::class)->runDue();
        $delivery = EnterpriseWebhookDelivery::query()->first();
        $this->assertSame(EnterpriseWebhookDelivery::FAILED, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertEqualsWithDelta(now()->addSeconds(60)->timestamp, $delivery->next_attempt_at->timestamp, 5);

        // Not due yet: a run now attempts nothing.
        $this->assertSame(0, app(WebhookDispatcher::class)->runDue());

        // Force due and exhaust the cap → dead, no further retry scheduled.
        for ($i = 0; $i < 5; $i++) {
            $row = EnterpriseWebhookDelivery::query()->first();
            if ($row->status === EnterpriseWebhookDelivery::DEAD) {
                break;
            }
            $row->update(['next_attempt_at' => now()->subMinute()]);
            app(WebhookDispatcher::class)->runDue();
        }

        $delivery->refresh();
        $this->assertSame(EnterpriseWebhookDelivery::DEAD, $delivery->status);
        $this->assertSame(3, $delivery->attempts);
        $this->assertNull($delivery->next_attempt_at);
    }

    public function test_signer_rejects_a_stale_or_tampered_signature(): void
    {
        $signer = app(WebhookSigner::class);
        $body = '{"a":1}';
        $ts = now()->timestamp;
        $sig = $signer->signature('s', $ts, $body);

        $this->assertTrue($signer->verify('s', $ts, $body, $sig));
        $this->assertFalse($signer->verify('s', $ts, $body.'x', $sig), 'tampered body');
        $this->assertFalse($signer->verify('wrong', $ts, $body, $sig), 'wrong secret');
        $this->assertFalse($signer->verify('s', $ts - 10_000, $body, $sig), 'stale timestamp');
    }

    // ------------------------------------------------------------ inbound receiver

    public function test_receive_endpoint_is_idempotent_and_loop_safe(): void
    {
        config(['app.url' => 'https://me.example.com']);
        EnterpriseInstallation::query()->create([
            'node_uuid' => (string) Str::uuid(), 'domain' => 'me.example.com', 'role' => 'leaf', 'is_self' => true,
        ]);

        // A parent connection supplies the shared secret the sender signs with.
        app(CredentialService::class)->issue($this->admin, 'peer.example.com', 'Peer');
        $credential = EnterpriseCredential::query()->latest('id')->first();
        EnterpriseConnection::query()->create([
            'direction' => EnterpriseConnection::FROM_CHILD, 'remote_domain' => 'peer.example.com',
            'credential_id' => $credential->id, 'status' => 'connected', 'connected_at' => now(),
        ]);

        $uuid = (string) Str::uuid();
        $send = function (array $payload) use ($credential) {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $headers = app(RequestSigner::class)->headers($credential->hmac_secret, 'POST', '/api/enterprise/webhooks/receive', $body, $credential->client_id);
            $server = ['CONTENT_TYPE' => 'application/json'];
            foreach ($headers as $k => $v) {
                $server['HTTP_'.str_replace('-', '_', strtoupper($k))] = $v;
            }

            return $this->call('POST', '/api/enterprise/webhooks/receive', [], [], [], $server, $body);
        };

        // First receipt stores it.
        $send(['event_id' => $uuid, 'type' => 'qc.approved', 'payload' => ['r' => 1], 'source_domain' => 'root.example.com'])
            ->assertOk()->assertJson(['stored' => true]);
        $this->assertSame(1, EnterpriseWebhookEvent::query()->count());

        // Same event_id again → idempotent no-op (still one row).
        $send(['event_id' => $uuid, 'type' => 'qc.approved', 'payload' => ['r' => 1], 'source_domain' => 'root.example.com'])->assertOk();
        $this->assertSame(1, EnterpriseWebhookEvent::query()->count());

        // An event claiming to originate here is dropped (loop prevention).
        $selfDomain = app(\LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity::class)->domain();
        $send(['event_id' => (string) Str::uuid(), 'type' => 'qc.approved', 'payload' => [], 'source_domain' => $selfDomain])
            ->assertStatus(202)->assertJson(['ignored' => 'loop']);
        $this->assertSame(1, EnterpriseWebhookEvent::query()->count());
    }
}
