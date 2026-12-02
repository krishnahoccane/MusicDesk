<?php

namespace Tests\Feature\Catalog;

use App\Enums\ReleaseStatus;
use App\Enums\SystemRole;
use App\Livewire\Releases\Show;
use App\Livewire\Tracks\Form as TrackForm;
use App\Models\QcWorkflow;
use App\Models\Release;
use App\Models\User;
use App\Services\Catalog\ReleaseWorkflow;
use App\Services\Qc\QcWorkflowEngine;
use Database\Seeders\CatalogReferenceSeeder;
use Database\Seeders\QcWorkflowSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\CreatesCatalog;
use Tests\TestCase;

/**
 * Release-side of quality control: the completeness gate shown on the release page, that content is
 * locked while a release is in QC, and that it reopens for editing after a rejection. The QC engine
 * itself (steps, reviewers, reverts, audit) is covered by Tests\Feature\Qc\QcWorkflowTest.
 */
class ReleaseWorkflowTest extends TestCase
{
    use CreatesCatalog, RefreshDatabase;

    protected User $artistManager;

    protected User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, CatalogReferenceSeeder::class, QcWorkflowSeeder::class]);
        $this->activateLicense();
        Storage::fake('local');

        $this->artistManager = $this->makeUser(SystemRole::ArtistManager);     // can submit, not review
        $this->reviewer = $this->makeUser(SystemRole::DistributionManager);    // can review

        // Make the reviewer an authorized reviewer on every step of the default workflow.
        foreach (QcWorkflow::query()->firstOrFail()->steps as $step) {
            $step->users()->sync([$this->reviewer->id]);
        }
    }

    public function test_incomplete_release_cannot_be_submitted(): void
    {
        $release = Release::factory()->create();

        Livewire::actingAs($this->artistManager)->test(Show::class, ['release' => $release])
            ->call('submit')
            ->assertDispatched('toast', type: 'danger');

        $this->assertSame(ReleaseStatus::Draft, $release->fresh()->status);
        $this->assertNull($release->fresh()->currentQcSubmission());

        $checklist = collect(app(ReleaseWorkflow::class)->checklist($release))->pluck('ok', 'label');
        $this->assertFalse($checklist[__('Artwork')]);
        $this->assertFalse($checklist[__('At least one track')]);
    }

    public function test_content_is_locked_during_qc_and_reopens_after_rejection(): void
    {
        $release = $this->completeRelease();
        $this->assertTrue(collect(app(ReleaseWorkflow::class)->checklist($release))->every(fn ($i) => $i['ok']));

        // Artist Manager submits for quality control.
        Livewire::actingAs($this->artistManager)->test(Show::class, ['release' => $release])->call('submit');
        $release->refresh();
        $this->assertSame(ReleaseStatus::Submitted, $release->status);
        $submission = $release->currentQcSubmission();
        $this->assertNotNull($submission);

        // The submitter cannot act on the QC review, and content is locked while under review.
        $this->actingAs($this->artistManager)->get(route('releases.edit', $release))->assertForbidden();
        $this->actingAs($this->artistManager)->get(route('releases.tracks.create', $release))->assertForbidden();
        Livewire::actingAs($this->artistManager)->test(TrackForm::class, ['track' => $this->trackOf($release)])
            ->set('title', 'Changed')->call('save')->assertForbidden();

        // A reviewer rejects the first step; the release becomes editable again.
        app(QcWorkflowEngine::class)->reject($this->reviewer, $submission->fresh(), 'Please fix the ℗ line.');
        $release->refresh();
        $this->assertSame(ReleaseStatus::Rejected, $release->status);
        $this->assertTrue($release->status->isEditable());
        $this->actingAs($this->artistManager)->get(route('releases.edit', $release))->assertOk();

        // The rejection reason is retained on the submission's audit trail.
        $this->assertSame(
            'Please fix the ℗ line.',
            $submission->fresh()->events()->where('action', 'rejected')->first()?->reason,
        );
    }

    public function test_release_that_passes_all_steps_becomes_ready_and_cannot_be_deleted(): void
    {
        $release = $this->completeRelease();
        $submission = app(QcWorkflowEngine::class)->submit($this->artistManager, $release);

        // Approve every step in order.
        foreach ($submission->snapshotSteps() as $i => $step) {
            app(QcWorkflowEngine::class)->approveStep($this->reviewer, $submission->fresh());
        }

        $release->refresh();
        $this->assertSame(ReleaseStatus::Ready, $release->status);

        // A release that has cleared QC is locked and cannot be deleted, even by an admin.
        $admin = $this->makeUser(SystemRole::SuperAdmin);
        Livewire::actingAs($admin)->test(Show::class, ['release' => $release])->call('delete')->assertForbidden();
        $this->assertNotSoftDeleted($release);
    }
}
