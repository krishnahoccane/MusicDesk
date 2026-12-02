<?php

namespace LabelDesk\Addons\EnterpriseConnect\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use LabelDesk\Addons\EnterpriseConnect\Services\WhiteLabelService;
use Livewire\Component;

/**
 * White-label configuration shown on the user edit page (via the core user-form
 * section hook). Every flag is persisted and ENFORCED server-side through
 * WhiteLabelService; the form only collects them. A non-root installation's
 * white-label domain is not live until the root approves it.
 */
class UserWhiteLabel extends Component
{
    public User $user;

    public bool $whitelabel_enabled = false;

    public ?string $whitelabel_domain = null;

    public bool $qc_module_enabled = false;

    public bool $child_whitelabel_enabled = false;

    public bool $approved_by_root = false;

    public function mount(User $user, WhiteLabelService $whitelabel): void
    {
        $this->authorize('enterprise.manage');
        $this->user = $user;

        $setting = $whitelabel->settingsFor($user);
        $this->whitelabel_enabled = (bool) $setting->whitelabel_enabled;
        $this->whitelabel_domain = $setting->whitelabel_domain;
        $this->qc_module_enabled = (bool) $setting->qc_module_enabled;
        $this->child_whitelabel_enabled = (bool) $setting->child_whitelabel_enabled;
        $this->approved_by_root = (bool) $setting->approved_by_root;
    }

    public function save(WhiteLabelService $whitelabel): void
    {
        $this->authorize('enterprise.manage'); // server-side gate, not just the UI

        $this->validate([
            'whitelabel_enabled' => 'boolean',
            'whitelabel_domain' => 'nullable|string|max:255|required_if:whitelabel_enabled,true',
            'qc_module_enabled' => 'boolean',
            'child_whitelabel_enabled' => 'boolean',
        ]);

        $setting = $whitelabel->saveSettings($this->user, [
            'whitelabel_enabled' => $this->whitelabel_enabled,
            'whitelabel_domain' => $this->whitelabel_domain,
            'qc_module_enabled' => $this->qc_module_enabled,
            'child_whitelabel_enabled' => $this->child_whitelabel_enabled,
        ]);

        $this->approved_by_root = (bool) $setting->approved_by_root;

        session()->flash('toast', ['type' => 'success', 'message' => $setting->approved_by_root
            ? __('White-label settings saved and authorized.')
            : __('White-label settings saved. The domain awaits approval from the root host.')]);
    }

    public function render(): View
    {
        return view('enterprise-connect::user-whitelabel');
    }
}
