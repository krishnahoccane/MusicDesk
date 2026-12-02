<?php

namespace LabelDesk\Addons\EnterpriseConnect\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookDelivery;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWebhookEndpoint;
use LabelDesk\Addons\EnterpriseConnect\Security\SsrfGuard;
use LabelDesk\Addons\EnterpriseConnect\Services\EnterpriseAudit;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;
use RuntimeException;

/**
 * Enterprise → Webhooks: manage subscriber endpoints and watch recent deliveries.
 * A new endpoint's signing secret is generated here and shown once; the URL is
 * SSRF-checked before it is saved.
 */
#[Layout('components.layouts.app')]
class EnterpriseWebhooks extends Component
{
    #[Validate('required|url|starts_with:https://')]
    public string $url = '';

    #[Validate('nullable|string|max:255')]
    public string $description = '';

    #[Validate('nullable|string|max:1000')]
    public string $events = '';

    public ?string $newSecret = null;

    public function mount(): void
    {
        $this->authorize('enterprise.manage');
    }

    public function add(SsrfGuard $ssrf, EnterpriseAudit $audit): void
    {
        $this->authorize('enterprise.manage');
        $this->validate();

        try {
            $ssrf->assertUrl($this->url);
        } catch (RuntimeException $e) {
            $this->addError('url', __('That URL is not allowed: :reason', ['reason' => $e->getMessage()]));

            return;
        }

        $secret = Str::random(48);
        $types = collect(preg_split('/[\s,]+/', $this->events, -1, PREG_SPLIT_NO_EMPTY))->values()->all();

        $endpoint = EnterpriseWebhookEndpoint::query()->create([
            'url' => $this->url,
            'secret' => $secret,
            'events' => $types ?: null,
            'active' => true,
            'description' => $this->description ?: null,
            'created_by' => auth()->id(),
        ]);

        $audit->log('webhook.created', __('Webhook endpoint added: :url', ['url' => $endpoint->url]), context: ['events' => $types]);

        $this->newSecret = $secret; // shown once
        $this->reset('url', 'description', 'events');
    }

    public function toggle(int $id): void
    {
        $this->authorize('enterprise.manage');
        $endpoint = EnterpriseWebhookEndpoint::query()->findOrFail($id);
        $endpoint->update(['active' => ! $endpoint->active]);
    }

    public function delete(int $id, EnterpriseAudit $audit): void
    {
        $this->authorize('enterprise.manage');
        $endpoint = EnterpriseWebhookEndpoint::query()->findOrFail($id);
        $endpoint->delete();
        $audit->log('webhook.deleted', __('Webhook endpoint removed: :url', ['url' => $endpoint->url]));
    }

    public function render(): View
    {
        return view('enterprise-connect::webhooks', [
            'endpoints' => EnterpriseWebhookEndpoint::query()->latest()->get(),
            'recentDeliveries' => EnterpriseWebhookDelivery::query()->with('event')->latest('id')->limit(20)->get(),
        ])->title(__('Enterprise webhooks'))->layoutData(['breadcrumbs' => [['label' => __('Enterprise')], ['label' => __('Webhooks')]]]);
    }
}
