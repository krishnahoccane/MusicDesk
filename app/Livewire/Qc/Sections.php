<?php

namespace App\Livewire\Qc;

use App\Enums\DeliveryStatus;
use App\Livewire\Concerns\EnforcesLicense;
use App\Services\Qc\QcSections;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One of the six Quality Control sidebar listings (QC Queue, Approved, Rejected, Drafts,
 * Takedown, Reverted). Each is a filtered, searchable, paginated release list.
 */
class Sections extends Component
{
    use EnforcesLicense, WithPagination;

    #[Locked]
    public string $section = 'queue';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'recent')]
    public string $sort = 'recent';

    public function mount(string $section): void
    {
        abort_unless(auth()->user()->can('qc.view'), 403);
        abort_unless(in_array($section, QcSections::SECTIONS, true), 404);
        $this->ensureFeature('releases');
        $this->section = $section;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function render(QcSections $sections): View
    {
        $query = $sections->query($this->section)
            ->with(['latestQcSubmission.submitter:id,name', 'artists:artists.id,artists.name', 'label:id,name'])
            ->withCount(['deliveries as active_takedowns_count' => fn ($q) => $q->whereIn('status', [DeliveryStatus::TakedownRequested->value, DeliveryStatus::TakenDown->value])]);

        if (trim($this->search) !== '') {
            $query->search(trim($this->search));
        }

        $query = match ($this->sort) {
            'title' => $query->orderBy('title'),
            'oldest' => $query->orderBy('updated_at'),
            default => $query->orderByDesc('updated_at'),
        };

        return view('livewire.qc.sections', [
            'releases' => $query->paginate(20),
            'section' => $this->section,
            'title' => QcSections::label($this->section),
            'icon' => QcSections::icon($this->section),
            'description' => QcSections::description($this->section),
            'count' => $sections->count($this->section),
        ])->title(__('QC').' · '.QcSections::label($this->section))
            ->layoutData(['breadcrumbs' => [['label' => __('Quality Control')], ['label' => QcSections::label($this->section)]]]);
    }
}
