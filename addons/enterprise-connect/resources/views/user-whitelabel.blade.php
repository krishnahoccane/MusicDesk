<form wire:submit="save" class="card" novalidate>
    <div class="card-header">
        <x-icon name="palette" size="18" class="text-muted" />
        <h2 class="card-title">{{ __('White-label (Enterprise Connect)') }}</h2>
    </div>
    <div class="card-body">
        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="ec-wl-enabled" wire:model="whitelabel_enabled" />
            <label class="form-check-label" for="ec-wl-enabled">{{ __('Enable white-label dashboard') }}</label>
        </div>

        <div class="mb-3">
            <label class="form-label" for="ec-wl-domain">{{ __('White-label domain') }}</label>
            <input type="text" id="ec-wl-domain" class="form-control @error('whitelabel_domain') is-invalid @enderror"
                   wire:model="whitelabel_domain" placeholder="label.example.com" />
            @error('whitelabel_domain') <div class="invalid-feedback">{{ $message }}</div> @enderror
            <div class="form-text">
                @if ($approved_by_root)
                    <span class="text-success">{{ __('Authorized by the root host.') }}</span>
                @else
                    {{ __('Validated and authorized centrally by the root host before it goes live.') }}
                @endif
            </div>
        </div>

        <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" role="switch" id="ec-wl-qc" wire:model="qc_module_enabled" />
            <label class="form-check-label" for="ec-wl-qc">{{ __('Enable QC module for this account') }}</label>
        </div>
        <div class="form-check form-switch mb-0">
            <input class="form-check-input" type="checkbox" role="switch" id="ec-wl-child" wire:model="child_whitelabel_enabled" />
            <label class="form-check-label" for="ec-wl-child">{{ __('Allow this account to white-label its own children') }}</label>
        </div>
    </div>
    <div class="card-body border-top d-flex justify-content-end">
        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
            <span wire:loading wire:target="save" class="spinner-border spinner-border-sm" aria-hidden="true"></span>
            {{ __('Save white-label settings') }}
        </button>
    </div>
</form>
