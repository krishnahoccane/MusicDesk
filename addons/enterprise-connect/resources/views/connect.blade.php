<div>
    <x-page-header :title="__('Settings')" :subtitle="__('Connect this installation to its parent in the label hierarchy.')" />

    @include('livewire.settings._tabs')

    <div class="row g-3">
        <div class="col-xl-7">
            @if ($connection)
                <x-alert variant="success" class="mb-3" :title="__('Connected')">
                    {{ __('Connected to :domain at depth :depth.', ['domain' => $connection->remote_domain, 'depth' => $connection->depth]) }}
                </x-alert>
            @elseif ($locked)
                <x-alert variant="warning" class="mb-3" :title="__('Production locked')">
                    {{ __('This installation is part of an enterprise and must be connected to its parent before releases can be changed.') }}
                </x-alert>
            @endif

            <form wire:submit="connect" class="card" novalidate>
                <div class="card-header">
                    <x-icon name="link" size="18" />
                    <h2 class="card-title">{{ __('Connect to parent') }}</h2>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="ec-endpoint">{{ __('Parent API endpoint') }}</label>
                        <input type="url" id="ec-endpoint" class="form-control @error('parent_endpoint') is-invalid @enderror"
                               wire:model="parent_endpoint" placeholder="https://parent.example.com/api" />
                        @error('parent_endpoint') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <div class="form-text">{{ __('The https:// base URL of your parent installation. Private and local addresses are rejected.') }}</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ec-client-id">{{ __('Client ID') }}</label>
                        <input type="text" id="ec-client-id" class="form-control @error('client_id') is-invalid @enderror" wire:model="client_id" />
                        @error('client_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ec-client-secret">{{ __('Client secret') }}</label>
                        <input type="password" id="ec-client-secret" class="form-control @error('client_secret') is-invalid @enderror" wire:model="client_secret" autocomplete="off" />
                        @error('client_secret') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <div class="form-text">{{ __('Issued to you by your parent. It is stored encrypted and never shown again.') }}</div>
                    </div>
                </div>
                <div class="card-body border-top d-flex justify-content-end">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="connect">
                        <span wire:loading wire:target="connect" class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                        {{ $connection ? __('Reconnect') : __('Connect to parent') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
