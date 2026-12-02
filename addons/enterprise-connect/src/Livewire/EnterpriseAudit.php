<?php

namespace LabelDesk\Addons\EnterpriseConnect\Livewire;

use Illuminate\Contracts\View\View;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseAuditLog;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Enterprise → Audit log: the append-only trail of chain operations (connections,
 * white-label decisions, QC configuration, webhook changes).
 */
#[Layout('components.layouts.app')]
class EnterpriseAudit extends Component
{
    use WithPagination;

    public string $action = '';

    public function mount(): void
    {
        $this->authorize('enterprise.view');
    }

    public function render(): View
    {
        $logs = EnterpriseAuditLog::query()
            ->when($this->action !== '', fn ($q) => $q->where('action', $this->action))
            ->latest('id')
            ->paginate(25);

        return view('enterprise-connect::audit', [
            'logs' => $logs,
            'actions' => EnterpriseAuditLog::query()->distinct()->orderBy('action')->pluck('action'),
        ])->title(__('Enterprise audit log'))->layoutData(['breadcrumbs' => [['label' => __('Enterprise')], ['label' => __('Audit log')]]]);
    }
}
