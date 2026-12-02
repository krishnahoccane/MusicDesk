<div>
    <x-page-header :title="__('Enterprise webhooks')" :subtitle="__('Deliver chain events to your systems, signed and retried.')" />

    @if ($newSecret)
        <x-alert variant="success" class="mb-3" :title="__('Endpoint added — signing secret (shown once)')">
            <code class="user-select-all">{{ $newSecret }}</code>
            <div class="form-text">{{ __('Store this now. It signs every delivery and is never shown again.') }}</div>
        </x-alert>
    @endif

    <div class="row g-3">
        <div class="col-xl-5">
            <form wire:submit="add" class="card" novalidate>
                <div class="card-header"><x-icon name="webhook" size="18" /><h2 class="card-title">{{ __('Add endpoint') }}</h2></div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="ec-url">{{ __('Endpoint URL') }}</label>
                        <input type="url" id="ec-url" class="form-control @error('url') is-invalid @enderror" wire:model="url" placeholder="https://example.com/hooks/enterprise" />
                        @error('url') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <div class="form-text">{{ __('Must be https://. Private and local addresses are rejected.') }}</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ec-events">{{ __('Event types') }}</label>
                        <input type="text" id="ec-events" class="form-control @error('events') is-invalid @enderror" wire:model="events" placeholder="release.forwarded, qc.rejected" />
                        @error('events') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <div class="form-text">{{ __('Comma-separated. Leave blank for all events.') }}</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ec-desc">{{ __('Description') }}</label>
                        <input type="text" id="ec-desc" class="form-control" wire:model="description" />
                    </div>
                </div>
                <div class="card-body border-top d-flex justify-content-end">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="add">{{ __('Add endpoint') }}</button>
                </div>
            </form>
        </div>

        <div class="col-xl-7">
            <div class="card mb-3">
                <div class="card-header"><h2 class="card-title">{{ __('Endpoints') }}</h2></div>
                <div class="card-body p-0">
                    @forelse ($endpoints as $endpoint)
                        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <div class="text-truncate">
                                <div class="text-truncate">{{ $endpoint->url }}</div>
                                <div class="text-muted small">{{ $endpoint->events ? implode(', ', $endpoint->events) : __('all events') }}</div>
                            </div>
                            <div class="d-flex gap-2 align-items-center">
                                <x-badge :variant="$endpoint->active ? 'success' : 'secondary'">{{ $endpoint->active ? __('active') : __('paused') }}</x-badge>
                                <button class="btn btn-sm btn-outline-secondary" wire:click="toggle({{ $endpoint->id }})">{{ $endpoint->active ? __('Pause') : __('Resume') }}</button>
                                <button class="btn btn-sm btn-outline-danger" wire:click="delete({{ $endpoint->id }})" wire:confirm="{{ __('Remove this endpoint?') }}">{{ __('Remove') }}</button>
                            </div>
                        </div>
                    @empty
                        <div class="p-3"><x-empty-state :title="__('No endpoints yet')" icon="webhook" /></div>
                    @endforelse
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h2 class="card-title">{{ __('Recent deliveries') }}</h2></div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>{{ __('Event') }}</th><th>{{ __('Status') }}</th><th>{{ __('Attempts') }}</th></tr></thead>
                        <tbody>
                            @forelse ($recentDeliveries as $d)
                                <tr>
                                    <td>{{ $d->event?->type }} <span class="text-muted small">#{{ $d->sequence }}</span></td>
                                    <td>
                                        <x-badge :variant="match($d->status){ 'delivered' => 'success', 'dead' => 'danger', 'failed' => 'warning', default => 'secondary' }">{{ $d->status }}</x-badge>
                                    </td>
                                    <td>{{ $d->attempts }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-muted p-3">{{ __('No deliveries yet.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
