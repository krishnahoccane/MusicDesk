<?php

namespace LabelDesk\Addons\EnterpriseConnect\Livewire;

use Illuminate\Contracts\View\View;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Services\ChildOnboarding;
use LabelDesk\Addons\EnterpriseConnect\Services\ProductionLock;
use Livewire\Attributes\Validate;
use Livewire\Component;
use RuntimeException;

/**
 * Settings → Enterprise Connect: a child installation connects to its immediate
 * parent. Until connected, production is locked (releases cannot be changed).
 * The operator enters the parent API endpoint and the client id/secret the
 * parent issued, and "Connect to Parent" performs the handshake and unlocks.
 */
class ConnectToParent extends Component
{
    #[Validate('required|url|starts_with:https://')]
    public string $parent_endpoint = '';

    #[Validate('required|string|min:4')]
    public string $client_id = '';

    #[Validate('required|string|min:8')]
    public string $client_secret = '';

    public function mount(): void
    {
        $this->authorize('enterprise.manage');
    }

    public function connect(ChildOnboarding $onboarding): void
    {
        $this->authorize('enterprise.manage');
        $this->validate();

        try {
            $onboarding->connect($this->parent_endpoint, $this->client_id, trim($this->client_secret));
        } catch (RuntimeException $e) {
            $this->addError('parent_endpoint', $e->getMessage());

            return;
        }

        $this->reset('client_secret');
        session()->flash('toast', ['type' => 'success', 'message' => __('Connected to the parent. Production is now unlocked.')]);
    }

    public function render(): View
    {
        return view('enterprise-connect::connect', [
            'connection' => EnterpriseConnection::parent(),
            'locked' => app(ProductionLock::class)->locked(),
        ]);
    }
}
