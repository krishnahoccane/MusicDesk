<?php

namespace App\Livewire\Releases;

use App\Enums\ReleaseStatus;
use App\Livewire\Concerns\EnforcesLicense;
use App\Models\ActivityLog;
use App\Models\Release;
use App\Models\Track;
use App\Services\Catalog\ReleaseService;
use App\Services\Catalog\ReleaseWorkflow;
use App\Services\License\LicenseService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Release page: overview with completeness checklist and workflow actions,
 * tracks, and history.
 */
class Show extends Component
{
    use EnforcesLicense;

    public Release $release;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    public function mount(Release $release): void
    {
        $this->authorize('view', $release);
        $this->release = $release;

        if (! in_array($this->tab, $this->tabs(), true)) {
            $this->tab = 'overview';
        }
    }

    /**
     * @return list<string>
     */
    protected function tabs(): array
    {
        return array_values(array_filter([
            'overview',
            app(LicenseService::class)->canUse('tracks') && auth()->user()->can('tracks.view') ? 'tracks' : null,
            app(LicenseService::class)->canUse('distribution') && auth()->user()->can('distribution.view') ? 'distribution' : null,
            'history',
        ]));
    }

    public function show(string $tab): void
    {
        $this->tab = in_array($tab, $this->tabs(), true) ? $tab : 'overview';
    }

    #[On('release-updated')]
    public function refreshRelease(): void
    {
        $this->release->refresh();
    }

    /** Submit (or resubmit) the release to the Quality Control module. */
    public function submit(\App\Services\Qc\QcWorkflowEngine $engine): void
    {
        $this->ensureLicenseAllowsWrites();
        $this->ensureFeature('releases');

        try {
            $engine->submit(auth()->user(), $this->release);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'danger');

            return;
        }

        $this->release->refresh();
        $this->dispatch('toast', message: __('Submitted for quality control.'), type: 'success');
        $this->dispatch('release-updated');
    }

    public function delete(ReleaseService $releases)
    {
        $this->ensureLicenseAllowsWrites();
        $this->ensureFeature('releases');
        $this->authorize('delete', $this->release);

        try {
            $releases->delete(auth()->user(), $this->release);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'danger');

            return null;
        }

        session()->flash('success', __(':title has been deleted.', ['title' => $this->release->displayTitle()]));

        return $this->redirectRoute('releases.index');
    }

    public function restore(ReleaseService $releases): void
    {
        $this->ensureLicenseAllowsWrites();
        $this->ensureFeature('releases');
        $this->authorize('restore', $this->release);

        $releases->restore(auth()->user(), $this->release);
        $this->release->refresh();
        $this->dispatch('toast', message: __(':title has been restored.', ['title' => $this->release->displayTitle()]), type: 'success');
    }

    public function render(ReleaseWorkflow $workflow): View
    {
        $release = $this->release;
        $release->load(['artists:artists.id,artists.name,artists.photo_path', 'genre:id,name', 'language:id,name']);
        $release->loadCount(['tracks', 'deliveries']);

        $checklist = $workflow->checklist($release);
        $submission = $release->currentQcSubmission();
        $complete = collect($checklist)->every(fn ($i) => $i['ok']);
        // Submit is offered on a complete, editable release that is not already in QC.
        $canSubmit = ! $release->trashed()
            && auth()->user()->can('releases.submit')
            && in_array($release->status, [ReleaseStatus::Draft, ReleaseStatus::Rejected], true)
            && (! $submission || ! $submission->status->isOpen())
            && $complete;

        $data = [
            'tabs' => $this->tabs(),
            'checklist' => $checklist,
            'submission' => $submission,
            'canSubmit' => $canSubmit,
            'complete' => $complete,
        ];

        if ($this->tab === 'history') {
            $trackIds = Track::query()->where('release_id', $release->id)->pluck('id');
            $data['history'] = $release->history()->with('user:id,name,deleted_at')->get();
            $data['activity'] = ActivityLog::query()
                ->with('user:id,name,deleted_at')
                ->where(fn ($q) => $q
                    ->where(fn ($s) => $s->where('subject_type', $release->getMorphClass())->where('subject_id', $release->id))
                    ->orWhere(fn ($s) => $s->where('subject_type', (new Track)->getMorphClass())->whereIn('subject_id', $trackIds)))
                ->latest('id')->limit(50)->get();
        }

        return view('livewire.releases.show', $data)
            ->title($release->displayTitle())
            ->layoutData(['breadcrumbs' => [
                ['label' => __('Catalog')],
                ['label' => __('Releases'), 'url' => route('releases.index')],
                ['label' => $release->displayTitle()],
            ]]);
    }
}
