<?php

namespace Tests\Feature\Qc;

use App\Enums\QcStatus;
use App\Enums\QcStepStatus;
use App\Enums\ReleaseStatus;
use App\Enums\SystemRole;
use App\Exceptions\CatalogException;
use App\Livewire\Qc\Review as QcReview;
use App\Livewire\Releases\Show as ReleaseShow;
use App\Models\Artist;
use App\Models\Contributor;
use App\Models\Genre;
use App\Models\Language;
use App\Models\QcStep;
use App\Models\QcSubmission;
use App\Models\QcWorkflow;
use App\Models\Release;
use App\Models\User;
use App\Services\Qc\QcSections;
use App\Services\Qc\QcWorkflowEngine;
use Database\Seeders\CatalogReferenceSeeder;
use Database\Seeders\QcWorkflowSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QcWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $r1;

    protected User $r2;

    protected QcWorkflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, CatalogReferenceSeeder::class, QcWorkflowSeeder::class]);
        $this->admin = $this->makeUser(SystemRole::SuperAdmin);
        $this->activateLicense();
        $this->r1 = $this->makeUser(SystemRole::DistributionManager, ['name' => 'Rev One']);
        $this->r2 = $this->makeUser(SystemRole::DistributionManager, ['name' => 'Rev Two']);
        $this->workflow = QcWorkflow::query()->firstOrFail();
        // Assign both reviewers to every step by default.
        foreach ($this->workflow->steps as $step) {
            $step->users()->sync([$this->r1->id, $this->r2->id]);
        }
    }

    protected function engine(): QcWorkflowEngine
    {
        return app(QcWorkflowEngine::class);
    }

    protected function completeRelease(string $title = 'Test Release'): Release
    {
        $artist = Artist::factory()->create();
        $release = Release::factory()->create([
            'title' => $title, 'type' => 'single',
            'genre_id' => Genre::first()->id, 'language_id' => Language::first()->id,
            'release_date' => now()->addMonth(),
        ]);
        $release->forceFill(['artwork_path' => 'art.jpg', 'c_line' => '2026 X', 'p_line' => '2026 X'])->save();
        $release->artists()->sync([$artist->id => ['role' => 'primary', 'position' => 1]]);
        $track = $release->tracks()->create(['title' => $title, 'disc_number' => 1, 'position' => 1, 'explicit' => false]);
        $track->forceFill(['audio_path' => 'a.wav'])->save();
        $track->artists()->sync([$artist->id => ['role' => 'primary', 'position' => 1]]);
        $w = Contributor::query()->create(['name' => 'Writer']);
        $track->credits()->create(['contributor_id' => $w->id, 'role' => 'songwriter', 'share' => '100']);

        return $release->fresh();
    }

    // ------------------------------------------------------------ happy path

    public function test_a_release_passes_all_three_steps_and_becomes_ready(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);

        $this->assertSame(QcStatus::InProgress, $sub->status);
        $this->assertSame(ReleaseStatus::Submitted, $release->fresh()->status);
        $this->assertSame(0, $sub->current_step);

        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->assertSame(1, $sub->fresh()->current_step);
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->assertSame(2, $sub->fresh()->current_step);
        $this->engine()->approveStep($this->r1, $sub->fresh());

        $sub->refresh();
        $this->assertSame(QcStatus::Approved, $sub->status);
        $this->assertNull($sub->current_step);
        $this->assertSame(ReleaseStatus::Ready, $release->fresh()->status);
        $this->assertSame('approved', $sub->section());
        $this->assertSame(['approved', 'approved', 'approved'], $sub->executions->pluck('status')->map->value->all());
    }

    // ------------------------------------------------------------ rejection at each step

    public static function rejectionSteps(): array
    {
        return [[0], [1], [2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectionSteps')]
    public function test_rejection_stops_the_workflow(int $atStep): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        for ($i = 0; $i < $atStep; $i++) {
            $this->engine()->approveStep($this->r1, $sub->fresh());
        }

        $this->engine()->reject($this->r1, $sub->fresh(), 'Problem at step '.$atStep);

        $sub->refresh();
        $this->assertSame(QcStatus::Rejected, $sub->status);
        $this->assertSame(ReleaseStatus::Rejected, $release->fresh()->status);
        $this->assertTrue($release->fresh()->isEditable(), 'the release is editable after rejection');
        $active = $sub->executions->firstWhere('step_index', $atStep);
        $this->assertSame(QcStepStatus::Rejected, $active->status);
        $this->assertSame('Problem at step '.$atStep, $active->reason);
        $this->assertSame('rejected', $sub->section());
    }

    public function test_resubmitting_a_rejected_release_restarts_the_whole_workflow(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $this->engine()->approveStep($this->r1, $sub->fresh());   // step 0 approved
        $this->engine()->reject($this->r1, $sub->fresh(), 'fix artwork');

        $new = $this->engine()->resubmit($this->admin, $release->fresh());

        $this->assertSame(2, $new->revision);
        $this->assertSame(QcStatus::InProgress, $new->status);
        $this->assertSame(0, $new->current_step);
        $this->assertSame([QcStepStatus::Active, QcStepStatus::Pending, QcStepStatus::Pending], $new->executions->pluck('status')->values()->all());
        // Previous submission and its history are preserved.
        $this->assertSame(2, QcSubmission::query()->where('release_id', $release->id)->count());
        $this->assertSame(QcStatus::Rejected, QcSubmission::query()->where('release_id', $release->id)->where('revision', 1)->first()->status);
    }

    // ------------------------------------------------------------ revert to step

    public function test_revert_from_audio_to_metadata_keeps_nothing_and_resumes_at_metadata(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $this->engine()->approveStep($this->r1, $sub->fresh()); // metadata
        $this->engine()->approveStep($this->r1, $sub->fresh()); // artwork -> now at audio (index 2)

        $this->engine()->revertToStep($this->r1, $sub->fresh(), 0, 'metadata wrong');

        $sub->refresh();
        $this->assertSame(0, $sub->current_step);
        $this->assertSame(QcStatus::Reverted, $sub->status);
        $this->assertSame('step', $sub->reverted_to);
        $this->assertSame([QcStepStatus::Active, QcStepStatus::Invalidated, QcStepStatus::Invalidated], $sub->executions->pluck('status')->values()->all());
        $this->assertSame('reverted', $sub->section());
    }

    public function test_revert_from_audio_to_artwork_keeps_metadata_approval(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->engine()->approveStep($this->r1, $sub->fresh());

        $this->engine()->revertToStep($this->r1, $sub->fresh(), 1, 'artwork wrong');

        $sub->refresh();
        $this->assertSame(1, $sub->current_step);
        $this->assertSame([QcStepStatus::Approved, QcStepStatus::Active, QcStepStatus::Invalidated], $sub->executions->pluck('status')->values()->all());

        // Resuming from artwork completes normally.
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->assertSame(QcStatus::Approved, $sub->fresh()->status);
    }

    public function test_cannot_revert_to_a_later_or_current_step(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $this->engine()->approveStep($this->r1, $sub->fresh()); // at step 1
        $this->expectException(CatalogException::class);
        $this->engine()->revertToStep($this->r1, $sub->fresh(), 2, 'nope');
    }

    // ------------------------------------------------------------ revert to user

    public function test_revert_to_user_makes_the_release_editable_and_resubmit_restarts(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $this->engine()->approveStep($this->r1, $sub->fresh()); // at artwork

        $this->engine()->revertToUser($this->r1, $sub->fresh(), 'please fix the title');

        $sub->refresh();
        $this->assertSame(QcStatus::Reverted, $sub->status);
        $this->assertSame('user', $sub->reverted_to);
        $this->assertSame(ReleaseStatus::Rejected, $release->fresh()->status);
        $this->assertTrue($release->fresh()->isEditable());
        $this->assertSame('reverted', $sub->section());

        $new = $this->engine()->resubmit($this->admin, $release->fresh());
        $this->assertSame(2, $new->revision);
        $this->assertSame(0, $new->current_step);
    }

    // ------------------------------------------------------------ assignment / authorization

    public function test_each_step_records_its_reviewer_and_a_decided_step_is_never_re_decided(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);

        // Either assigned reviewer may act; r2 takes step 0.
        $this->engine()->approveStep($this->r2, $sub->fresh());
        $step0 = $sub->fresh()->executions->firstWhere('step_index', 0);
        $this->assertSame($this->r2->id, $step0->decided_by);
        $this->assertSame(QcStepStatus::Approved, $step0->status);

        // A stale reference still pointing at step 0 does not re-decide it: the engine always acts on the
        // live active step (now step 1), so step 0's decision is immutable and no conflict is possible.
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->assertSame($this->r2->id, $sub->fresh()->executions->firstWhere('step_index', 0)->decided_by, 'step 0 unchanged');
        $this->assertSame($this->r1->id, $sub->fresh()->executions->firstWhere('step_index', 1)->decided_by);
    }

    public function test_an_unassigned_user_cannot_review(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $outsider = $this->makeUser(SystemRole::Viewer); // qc.view but not assigned, no qc.review

        $this->assertFalse($this->engine()->canAct($outsider, $sub->fresh()));
        $this->expectException(CatalogException::class);
        $this->engine()->approveStep($outsider, $sub->fresh());
    }

    public function test_a_reviewer_cannot_approve_their_own_submission_without_override(): void
    {
        $release = $this->completeRelease();
        // r1 submits and is also an assigned reviewer.
        $this->r1->givePermissionTo('releases.submit');
        $sub = $this->engine()->submit($this->r1->fresh(), $release);
        $this->assertFalse($this->engine()->canAct($this->r1, $sub->fresh()), 'own submission blocked');
        // An admin override can act.
        $this->assertTrue($this->engine()->canAct($this->admin, $sub->fresh()));
    }

    // ------------------------------------------------------------ snapshots

    public function test_editing_the_workflow_does_not_change_submissions_in_progress(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);
        $this->assertCount(3, $sub->snapshotSteps());

        // Remove a step and rename another after submission.
        $this->workflow->steps()->where('position', '>', 1)->delete();
        $this->workflow->steps()->first()->update(['name' => 'Renamed']);

        $sub->refresh();
        $this->assertCount(3, $sub->snapshotSteps(), 'the submission keeps its original three steps');
        $this->assertSame('Metadata Validation', $sub->stepName(0));
        // It still completes over the original three steps.
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->assertSame(QcStatus::Approved, $sub->fresh()->status);
    }

    // ------------------------------------------------------------ sections + guards

    public function test_sections_place_releases_correctly(): void
    {
        $sections = app(QcSections::class);
        $draft = $this->completeRelease('Drafty');             // never submitted
        $queued = $this->completeRelease('Queued');
        $this->engine()->submit($this->admin, $queued);
        $done = $this->completeRelease('Done');
        $sub = $this->engine()->submit($this->admin, $done);
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->engine()->approveStep($this->r1, $sub->fresh());
        $this->engine()->approveStep($this->r1, $sub->fresh());

        $this->assertTrue($sections->query('drafts')->whereKey($draft->id)->exists());
        $this->assertTrue($sections->query('queue')->whereKey($queued->id)->exists());
        $this->assertTrue($sections->query('approved')->whereKey($done->id)->exists());
        $this->assertFalse($sections->query('queue')->whereKey($done->id)->exists());
        $this->assertSame(1, $sections->count('queue'));
    }

    public function test_submitting_needs_a_complete_release(): void
    {
        $release = Release::factory()->create(['title' => 'Empty', 'type' => 'single']);
        $this->expectException(CatalogException::class);
        $this->engine()->submit($this->admin, $release->fresh());
    }

    // ------------------------------------------------------------ UI wiring

    public function test_releases_page_submits_to_qc_and_no_longer_shows_the_old_workflow_buttons(): void
    {
        $release = $this->completeRelease();

        Livewire::actingAs($this->admin)->test(ReleaseShow::class, ['release' => $release])
            ->assertSee('Quality control')
            ->assertDontSee('Start review')      // old workflow action removed
            ->assertDontSee('Mark ready for delivery')
            ->call('submit')->assertHasNoErrors();

        $this->assertSame(ReleaseStatus::Submitted, $release->fresh()->status);
        $this->assertNotNull($release->fresh()->currentQcSubmission());
    }

    public function test_the_review_page_lets_an_assigned_reviewer_approve(): void
    {
        $release = $this->completeRelease();
        $sub = $this->engine()->submit($this->admin, $release);

        Livewire::actingAs($this->r1)->test(QcReview::class, ['release' => $release])
            ->assertSee('Metadata Validation')
            ->assertSee('Approve step')
            ->call('approve')->assertHasNoErrors();

        $this->assertSame(1, $sub->fresh()->current_step);
    }

    public function test_the_review_page_hides_actions_from_non_reviewers(): void
    {
        $release = $this->completeRelease();
        $this->engine()->submit($this->admin, $release);
        $viewer = $this->makeUser(SystemRole::Viewer);

        Livewire::actingAs($viewer)->test(QcReview::class, ['release' => $release])
            ->assertOk()->assertDontSee('Approve step');
    }
}
