<div class="card">
    <div class="card-header">
        <x-icon name="key-round" size="18" class="text-muted" />
        <h2 class="card-title">{{ __('Enterprise Connect credentials') }}</h2>
    </div>

    <div class="card-body">
        @if ($step === 'done')
            <x-alert variant="success" :title="__('Credential ready — copy it now')">
                <p class="mb-2">{{ __('This secret is shown only once. Store it securely.') }}</p>
                <dl class="ld-dl mb-0">
                    <dt>{{ __('Client ID') }}</dt><dd><code>{{ $issuedClientId }}</code></dd>
                    <dt>{{ __('Client secret') }}</dt><dd><code>{{ $issuedSecret }}</code></dd>
                    @if ($issuedHmac)
                        <dt>{{ __('Signing secret') }}</dt><dd><code>{{ $issuedHmac }}</code></dd>
                    @endif
                </dl>
            </x-alert>
            <button type="button" class="btn btn-light" wire:click="reset_flow">{{ __('Done') }}</button>

        @elseif ($step === 'password')
            <p class="text-muted small">{{ __('Issue a Client ID and secret so a child installation or API client can connect. You will confirm your password and an email code.') }}</p>
            <form wire:submit="startOtp" novalidate>
                <div class="mb-3">
                    <label class="form-label" for="ec-pw">{{ __('Confirm your password') }}</label>
                    <input type="password" id="ec-pw" class="form-control @error('password') is-invalid @enderror" wire:model="password" autocomplete="current-password" />
                    @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="startOtp">{{ __('Send email code') }}</button>
            </form>

        @elseif ($step === 'otp')
            <form wire:submit="issue" novalidate>
                <div class="mb-3">
                    <label class="form-label" for="ec-code">{{ __('Email code') }}</label>
                    <input type="text" id="ec-code" class="form-control @error('code') is-invalid @enderror" wire:model="code" inputmode="numeric" autocomplete="one-time-code" />
                    @error('code') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ec-domain">{{ __('Authorized domain') }}</label>
                    <input type="text" id="ec-domain" class="form-control @error('authorized_domain') is-invalid @enderror" wire:model="authorized_domain" placeholder="child.example.com" />
                    @error('authorized_domain') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    <div class="form-text">{{ __('The credential will only work from this domain.') }}</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ec-label">{{ __('Label (optional)') }}</label>
                    <input type="text" id="ec-label" class="form-control" wire:model="label" />
                </div>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="issue">{{ __('Issue credential') }}</button>
                <button type="button" class="btn btn-light" wire:click="reset_flow">{{ __('Cancel') }}</button>
            </form>
        @endif
    </div>

    @if ($credentials->isNotEmpty())
        <div class="card-body border-top">
            <h3 class="h6">{{ __('Your credentials') }}</h3>
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>{{ __('Client ID') }}</th><th>{{ __('Domain') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($credentials as $cred)
                        <tr>
                            <td><code>{{ $cred->client_id }}</code></td>
                            <td>{{ $cred->authorized_domain }}</td>
                            <td>
                                @if ($cred->revoked_at)
                                    <span class="badge text-bg-secondary">{{ __('Revoked') }}</span>
                                @else
                                    <span class="badge text-bg-success">{{ __('Active') }}</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @unless ($cred->revoked_at)
                                    <button type="button" class="btn btn-sm btn-light" wire:click="rotate({{ $cred->id }})">{{ __('Rotate') }}</button>
                                    <button type="button" class="btn btn-sm btn-light text-danger" wire:click="revoke({{ $cred->id }})"
                                            wire:confirm="{{ __('Revoke this credential? Any node using it will be disconnected immediately.') }}">{{ __('Revoke') }}</button>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
