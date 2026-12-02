<?php

namespace App\Livewire\Qc;

use App\Livewire\Concerns\EnforcesLicense;
use App\Models\QcSubmission;
use App\Models\Release;
use App\Models\User;
use App\Services\Qc\QcWorkflowEngine;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

/**
 * The QC review page for one release: release details, the step-by-step workflow timeline, the
 * reviewer actions allowed right now (approve, reject, revert to a step, revert to the submitter,
 * comment), and the full audit history. Submitters see progress and feedback and can resubmit.
 */
class Review extends Component
{
    use EnforcesLicense;

    #[Locked]
    public int $releaseId;

    /** The action awaiting confirmation: reject | revert_step | revert_user | comment. */
    public ?string $pendingAction = null;

    public string $reason = '';

    public string $comment = '';

    public ?int $revertTarget = null;

    public function mount(Release $release): void
    {
        $this->releaseId = $release->id;
        abort_unless($this->canView($release), 403);
        $this->ensureFeature('releases');
    }

    protected function release(): Release
    {
        return Release::query()->withoutGlobalScope('artist-account')->withTrashed()->findOrFail($this->releaseId);
    }

    protected function submission(): ?QcSubmission
    {
        return $this->release()->currentQcSubmission();
    }

    protected function canView(Release $release): bool
    {
        $user = auth()->user();
        if ($user->can('qc.view') || $user->can('qc.manage')) {
            return true;
        }
        // The submitter can always follow their own release.
        return (int) ($release->currentQcSubmission()?->submitted_by) === $user->id;
    }

    // ------------------------------------------------------------ reviewer actions

    public function start(string $action, ?int $target = null): void
    {
        $this->pendingAction = $action;
        $this->revertTarget = $target;
        $this->reason = '';
        $this->resetValidation();
    }

    public function cancel(): void
    {
        $this->reset('pendingAction', 'reason', 'revertTarget');
        $this->resetValidation();
    }

    public function approve(QcWorkflowEngine $engine): void
    {
        $this->run(fn () => $engine->approveStep(auth()->user(), $this->submission(), $this->reason !== '' ? $this->reason : null), __('Step approved.'));
    }

    public function reject(QcWorkflowEngine $engine): void
    {
        $this->validate(['reason' => ['required', 'string', 'max:3000']], [], ['reason' => __('reason')]);
        $this->run(fn () => $engine->reject(auth()->user(), $this->submission(), $this->reason), __('Release rejected.'));
    }

    public function revertToStep(QcWorkflowEngine $engine): void
    {
        $this->validate([
            'revertTarget' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:3000'],
        ], [], ['revertTarget' => __('step'), 'reason' => __('reason')]);
        $this->run(fn () => $engine->revertToStep(auth()->user(), $this->submission(), (int) $this->revertTarget, $this->reason), __('Reverted to an earlier step.'));
    }

    public function revertToUser(QcWorkflowEngine $engine): void
    {
        $this->validate(['reason' => ['required', 'string', 'max:3000']], [], ['reason' => __('instructions')]);
        $this->run(fn () => $engine->revertToUser(auth()->user(), $this->submission(), $this->reason), __('Returned to the submitter.'));
    }

    public function addComment(QcWorkflowEngine $engine): void
    {
        $this->validate(['comment' => ['required', 'string', 'max:3000']], [], ['comment' => __('comment')]);
        try {
            $engine->addComment(auth()->user(), $this->submission(), $this->comment);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'danger');

            return;
        }
        $this->reset('comment');
        $this->dispatch('toast', message: __('Comment added.'), type: 'success');
    }

    public function resubmit(QcWorkflowEngine $engine): void
    {
        $this->ensureLicenseAllowsWrites();
        try {
            $engine->resubmit(auth()->user(), $this->release());
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'danger');

            return;
        }
        $this->dispatch('toast', message: __('Resubmitted for quality control.'), type: 'success');
    }

    protected function run(callable $fn, string $success): void
    {
        $this->ensureLicenseAllowsWrites();
        try {
            $fn();
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'danger');

            return;
        }
        $this->reset('pendingAction', 'reason', 'revertTarget');
        $this->dispatch('toast', message: $success, type: 'success');
    }

    // ------------------------------------------------------------ view

    /** Names for a set of user ids. @return Collection<int, string> */
    protected function names(array $ids): Collection
    {
        return $ids === [] ? collect() : User::query()->whereIn('id', $ids)->pluck('name', 'id');
    }

    public function render(QcWorkflowEngine $engine): View
    {
        $release = $this->release();
        $release->load(['artists:artists.id,artists.name', 'genre:id,name', 'language:id,name', 'tracks']);
        $submission = $this->submission();
        $user = auth()->user();

        $canAct = $submission && $engine->canAct($user, $submission);
        $isSubmitter = $submission && (int) $submission->submitted_by === $user->id;

        $names = collect();
        $steps = [];
        if ($submission) {
            $submission->load(['executions.decider:id,name', 'submitter:id,name']);
            $allIds = collect($submission->snapshotSteps())->flatMap(fn ($s) => $s['user_ids'] ?? [])->unique()->values()->all();
            $names = $this->names($allIds);
            $steps = $submission->timeline();
        }

        return view('livewire.qc.review', [
            'release' => $release,
            'submission' => $submission,
            'steps' => $steps,
            'names' => $names,
            'canAct' => $canAct,
            'isSubmitter' => $isSubmitter,
            'canResubmit' => $submission && $isSubmitter && $submission->status->value === 'rejected'
                || ($submission && $isSubmitter && $submission->status->value === 'reverted' && $submission->reverted_to === 'user'),
            'events' => $submission ? $submission->events()->with('user:id,name')->limit(100)->get() : collect(),
            'comments' => $submission ? $submission->comments()->with('user:id,name')->get() : collect(),
            'history' => QcSubmission::query()->where('release_id', $release->id)->orderByDesc('revision')->get(),
        ])->title(__('QC: :title', ['title' => $release->displayTitle()]))
            ->layoutData(['breadcrumbs' => [
                ['label' => __('Quality Control'), 'url' => route('qc.queue')],
                ['label' => $release->displayTitle()],
            ]]);
    }
}
