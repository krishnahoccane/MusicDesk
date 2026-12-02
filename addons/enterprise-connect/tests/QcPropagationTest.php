<?php

namespace LabelDesk\Addons\EnterpriseConnect\Tests;

use App\Enums\QcStatus;
use App\Enums\ReleaseStatus;
use App\Enums\SystemRole;
use App\Models\Artist;
use App\Models\Contributor;
use App\Models\Genre;
use App\Models\Language;
use App\Models\QcEvent;
use App\Models\QcSubmission;
use App\Models\QcWorkflow;
use App\Models\Release;
use App\Models\User;
use App\Services\Qc\QcWorkflowEngine;
use Database\Seeders\CatalogReferenceSeeder;
use Database\Seeders\QcWorkflowSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Security\RequestSigner;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\Qc\QcPropagator;
use Tests\Concerns\InstallsAddons;
use Tests\TestCase;

/**
 * Multi-tier QC propagation: a tier's QC stage gates only its own forward (enabled
 * waits for reviewers; disabled auto-accepts), and a decision cascades down to the
 * origin preserving the reason and the deciding tier.
 */
class QcPropagationTest extends TestCase
{
    use InstallsAddons, RefreshDatabase;

    protected User $admin;

    protected User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed([RolesAndPermissionsSeeder::class, CatalogReferenceSeeder::class, QcWorkflowSeeder::class]);
        $this->activateLicense();
        $this->installAddon(base_path('addons/enterprise-connect'));

        $this->admin = $this->makeUser(SystemRole::SuperAdmin);
        $this->reviewer = $this->makeUser(SystemRole::DistributionManager, ['name' => 'Rev One']);
        foreach (QcWorkflow::query()->firstOrFail()->steps as $step) {
            $step->users()->sync([$this->reviewer->id]);
        }
    }

    // ------------------------------------------------------------ helpers

    protected function selfNode(string $domain, bool $qcEnabled, bool $isRoot = false): EnterpriseInstallation
    {
        return EnterpriseInstallation::query()->create([
            'node_uuid' => (string) Str::uuid(),
            'domain' => $domain,
            'role' => $isRoot ? 'root' : 'leaf',
            'is_self' => true,
            'is_root' => $isRoot,
            'depth' => $isRoot ? 0 : 2,
            'meta' => ['qc_enabled' => $qcEnabled],
        ]);
    }

    protected function parentConnection(): EnterpriseConnection
    {
        return EnterpriseConnection::query()->create([
            'direction' => EnterpriseConnection::TO_PARENT,
            'remote_domain' => '8.8.8.8',
            'parent_endpoint' => 'https://8.8.8.8/api',
            'client_id' => 'EC-parent-client',
            'client_secret' => 'secret-value',
            'hmac_secret' => 'shared-hmac-secret-value',
            'status' => 'connected',
            'connected_at' => now(),
        ]);
    }

    protected function childConnection(string $domain): EnterpriseConnection
    {
        $credential = app(CredentialService::class)->issue($this->admin, $domain, 'Child');

        return EnterpriseConnection::query()->create([
            'direction' => EnterpriseConnection::FROM_CHILD,
            'remote_domain' => $domain,
            'credential_id' => EnterpriseCredential::query()->latest('id')->first()->id,
            'status' => 'connected',
            'connected_at' => now(),
        ]);
    }

    protected function completeRelease(string $title = 'Glass City'): Release
    {
        $artist = Artist::factory()->create();
        $release = Release::factory()->create([
            'title' => $title, 'type' => 'single',
            'genre_id' => Genre::first()->id, 'language_id' => Language::first()->id,
            'release_date' => now()->addMonth(), 'upc' => '1941570109481',
        ]);
        $release->forceFill(['artwork_path' => 'art.jpg', 'c_line' => '2026 X', 'p_line' => '2026 X'])->save();
        $release->artists()->sync([$artist->id => ['role' => 'primary', 'position' => 1]]);
        $track = $release->tracks()->create(['title' => $title, 'disc_number' => 1, 'position' => 1, 'explicit' => false, 'isrc' => 'USABC2612345']);
        $track->forceFill(['audio_path' => 'a.wav'])->save();
        $track->artists()->sync([$artist->id => ['role' => 'primary', 'position' => 1]]);
        $w = Contributor::query()->create(['name' => 'Writer']);
        $track->credits()->create(['contributor_id' => $w->id, 'role' => 'songwriter', 'share' => '100']);

        return $release->fresh();
    }

    protected function engine(): QcWorkflowEngine
    {
        return app(QcWorkflowEngine::class);
    }

    // ------------------------------------------------------------ up the chain

    public function test_disabled_tier_auto_accepts_and_forwards_up(): void
    {
        config(['app.url' => 'https://child.example.com']);
        $this->selfNode('child.example.com', qcEnabled: false);
        $this->parentConnection();
        Http::fake(['*' => Http::response(['upstream_release_id' => 99], 200)]);

        $release = $this->completeRelease();
        $this->engine()->submit($this->admin, $release);

        // Auto-accepted locally (QC disabled here) and delivered upstream.
        $this->assertSame(ReleaseStatus::Ready, $release->fresh()->status, 'disabled tier auto-accepts');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/enterprise/release/submit'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/enterprise/release/finalize'));

        $mapping = EnterpriseReleaseMapping::forRelease($release->id);
        $this->assertSame('forwarded', $mapping->qc_state);
        $this->assertSame(99, $mapping->upstream_release_id);
    }

    public function test_enabled_tier_waits_for_reviewers_then_forwards_on_completion(): void
    {
        config(['app.url' => 'https://child.example.com']);
        $this->selfNode('child.example.com', qcEnabled: true);
        $this->parentConnection();
        Http::fake(['*' => Http::response([], 200)]);

        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);

        // Not forwarded while QC is still in progress at this tier.
        Http::assertNothingSent();

        foreach (QcWorkflow::query()->firstOrFail()->steps as $_) {
            $this->engine()->approveStep($this->reviewer, $sub->fresh());
        }

        $this->assertSame(QcStatus::Approved, $sub->fresh()->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/enterprise/release/submit'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/enterprise/release/finalize'));
    }

    // ------------------------------------------------------------ down the chain

    public function test_rejection_cascades_down_preserving_reason_and_source(): void
    {
        config(['app.url' => 'https://mid.example.com']);
        $this->selfNode('mid.example.com', qcEnabled: true);
        $this->childConnection('9.9.9.9');
        Http::fake(['*' => Http::response(['applied' => true], 200)]);

        // A mirror that this node already passed and forwarded (so its submission is closed).
        $release = $this->completeRelease('From Child');
        $mapping = EnterpriseReleaseMapping::query()->create([
            'release_id' => $release->id, 'origin_node_uuid' => 'origin-uuid', 'origin_domain' => '9.9.9.9',
            'origin_release_id' => 7, 'via_domain' => '9.9.9.9', 'direction' => 'upstream',
            'submitted_by_name' => 'Child Op', 'qc_state' => 'forwarded',
        ]);
        QcSubmission::query()->create([
            'release_id' => $release->id, 'qc_workflow_id' => QcWorkflow::query()->first()->id,
            'revision' => 1, 'status' => QcStatus::Approved->value, 'workflow_snapshot' => ['steps' => []],
            'submitted_by' => $this->admin->id,
        ]);

        app(QcPropagator::class)->receiveDecision([
            'origin_node_uuid' => 'origin-uuid', 'origin_release_id' => 7,
            'decision' => 'rejected', 'reason' => 'Fix the ℗ line.', 'source_domain' => 'root.example.com',
        ]);

        // This node is made editable again and the audit row carries the original reason + deciding tier.
        $this->assertSame(ReleaseStatus::Rejected, $release->fresh()->status);
        $event = QcEvent::query()->where('action', 'rejected')->latest('id')->first();
        $this->assertSame('Fix the ℗ line.', $event->reason);
        $this->assertSame('root.example.com', $event->meta['enterprise_source']);
        $this->assertSame('rejected', $mapping->fresh()->qc_state);

        // And the decision is relayed one hop further toward the origin, unchanged.
        Http::assertSent(function ($r) {
            return str_contains($r->url(), '/enterprise/qc/decision')
                && $r['decision'] === 'rejected'
                && $r['reason'] === 'Fix the ℗ line.'
                && $r['source_domain'] === 'root.example.com';
        });
    }

    public function test_approval_relays_down_without_reopening_a_passed_release(): void
    {
        config(['app.url' => 'https://mid.example.com']);
        $this->selfNode('mid.example.com', qcEnabled: true);
        $this->childConnection('9.9.9.9');
        Http::fake(['*' => Http::response(['applied' => true], 200)]);

        $release = $this->completeRelease('Approved Mirror');
        $release->forceFill(['status' => ReleaseStatus::Ready->value])->save();
        EnterpriseReleaseMapping::query()->create([
            'release_id' => $release->id, 'origin_node_uuid' => 'origin-uuid', 'origin_domain' => '9.9.9.9',
            'origin_release_id' => 8, 'via_domain' => '9.9.9.9', 'direction' => 'upstream', 'qc_state' => 'forwarded',
        ]);

        app(QcPropagator::class)->receiveDecision([
            'origin_node_uuid' => 'origin-uuid', 'origin_release_id' => 8,
            'decision' => 'approved', 'reason' => null, 'source_domain' => 'root.example.com',
        ]);

        $this->assertSame(ReleaseStatus::Ready, $release->fresh()->status, 'an approved release is not reopened');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/enterprise/qc/decision') && $r['decision'] === 'approved');
    }

    public function test_origin_leaf_reopens_on_rejection_and_sends_nothing_further(): void
    {
        config(['app.url' => 'https://origin.example.com']);
        $this->selfNode('origin.example.com', qcEnabled: true);
        Http::fake();

        // The origin's own release: no via_domain, origin_node_uuid is this install.
        $self = EnterpriseInstallation::selfNode();
        $release = $this->completeRelease('Our Own');
        $release->forceFill(['status' => ReleaseStatus::Ready->value])->save();
        EnterpriseReleaseMapping::query()->create([
            'release_id' => $release->id, 'origin_node_uuid' => $self->node_uuid, 'origin_domain' => 'origin.example.com',
            'origin_release_id' => $release->id, 'via_domain' => null, 'direction' => 'local', 'qc_state' => 'forwarded',
        ]);
        QcSubmission::query()->create([
            'release_id' => $release->id, 'qc_workflow_id' => QcWorkflow::query()->first()->id,
            'revision' => 1, 'status' => QcStatus::Approved->value, 'workflow_snapshot' => ['steps' => []],
            'submitted_by' => $this->admin->id,
        ]);

        app(QcPropagator::class)->receiveDecision([
            'origin_node_uuid' => $self->node_uuid, 'origin_release_id' => $release->id,
            'decision' => 'reverted_user', 'reason' => 'Please correct the title.', 'source_domain' => 'root.example.com',
        ]);

        $this->assertSame(ReleaseStatus::Rejected, $release->fresh()->status);
        $this->assertSame('user', QcSubmission::query()->where('release_id', $release->id)->first()->reverted_to);
        Http::assertNothingSent(); // the origin is the end of the chain
    }

    // ------------------------------------------------------------ inbound endpoint auth

    public function test_qc_decision_endpoint_requires_a_signed_parent(): void
    {
        config(['app.url' => 'https://child.example.com']);
        $this->selfNode('child.example.com', qcEnabled: true);

        // This node's parent connection (the shared secret the parent signs with).
        EnterpriseConnection::query()->create([
            'direction' => EnterpriseConnection::TO_PARENT, 'remote_domain' => 'parent.example.com',
            'parent_endpoint' => 'https://8.8.8.8/api', 'client_id' => 'EC-parent-xyz',
            'client_secret' => 's', 'hmac_secret' => 'parent-shared-secret', 'status' => 'connected', 'connected_at' => now(),
        ]);

        $body = json_encode(['origin_node_uuid' => 'o', 'origin_release_id' => 1, 'decision' => 'approved'], JSON_UNESCAPED_SLASHES);

        // Unsigned → 401.
        $this->call('POST', '/api/enterprise/qc/decision', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(401);

        // Signed with the parent's shared secret and client id → authenticated (200; unknown release = applied:false).
        $signer = app(RequestSigner::class);
        $headers = $signer->headers('parent-shared-secret', 'POST', '/api/enterprise/qc/decision', $body, 'EC-parent-xyz');
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.str_replace('-', '_', strtoupper($k))] = $v;
        }
        $this->call('POST', '/api/enterprise/qc/decision', [], [], [], $server, $body)
            ->assertOk()->assertJson(['applied' => false]);
    }
}
