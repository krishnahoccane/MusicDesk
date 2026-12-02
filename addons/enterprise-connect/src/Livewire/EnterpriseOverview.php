<?php

namespace LabelDesk\Addons\EnterpriseConnect\Livewire;

use Illuminate\Contracts\View\View;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseDomain;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWhitelabelRequest;
use LabelDesk\Addons\EnterpriseConnect\Services\EnterpriseAudit;
use LabelDesk\Addons\EnterpriseConnect\Services\Qc\QcPropagator;
use LabelDesk\Addons\EnterpriseConnect\Services\RootHostDetector;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Enterprise → Overview: the operational picture of this node in the chain —
 * root-host status and hierarchy, the parent link and connected children, pending
 * white-label requests, domain authorization, this tier's QC configuration and
 * recent cross-node release sync.
 */
#[Layout('components.layouts.app')]
class EnterpriseOverview extends Component
{
    public bool $qcEnabled = true;

    public function mount(QcPropagator $qc): void
    {
        $this->authorize('enterprise.view');
        $this->qcEnabled = $qc->tierQcEnabled();
    }

    /** Toggle this tier's QC stage (governs only this node; disabled = auto-accept + forward). */
    public function toggleQc(QcPropagator $qc, EnterpriseAudit $audit): void
    {
        $this->authorize('enterprise.manage');
        $this->qcEnabled = ! $this->qcEnabled;
        $qc->setTierQcEnabled($this->qcEnabled);
        $audit->log('qc.config', __('QC stage :state at this tier', ['state' => $this->qcEnabled ? __('enabled') : __('disabled')]), context: ['qc_enabled' => $this->qcEnabled]);
        $this->dispatch('toast', message: __('QC configuration saved.'));
    }

    public function render(): View
    {
        $self = EnterpriseInstallation::selfNode();

        return view('enterprise-connect::overview', [
            'self' => $self,
            'status' => app(RootHostDetector::class)->detect(),
            'parent' => EnterpriseConnection::parent(),
            'children' => EnterpriseConnection::query()->children()->whereNull('revoked_at')->orderByDesc('connected_at')->get(),
            'nodes' => EnterpriseInstallation::query()->orderBy('depth')->get(),
            'pendingRequests' => EnterpriseWhitelabelRequest::query()->where('status', 'pending')->latest()->limit(10)->get(),
            'domains' => EnterpriseDomain::query()->latest()->limit(10)->get(),
            'recentReleases' => EnterpriseReleaseMapping::query()->latest('last_synced_at')->limit(10)->get(),
        ])->title(__('Enterprise'))->layoutData(['breadcrumbs' => [['label' => __('Enterprise')], ['label' => __('Overview')]]]);
    }
}
