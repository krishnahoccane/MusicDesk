<div>
    <x-page-header :title="__('Enterprise')" :subtitle="__('This installation\'s place in the label hierarchy.')" />

    <div class="row g-3">
        {{-- Root-host status --}}
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <x-icon name="network" size="18" />
                    <h2 class="card-title">{{ __('Root host') }}</h2>
                </div>
                <div class="card-body">
                    @if ($status->isRoot)
                        <x-badge variant="success">{{ __('This install is the root host') }}</x-badge>
                    @elseif ($status->resolved())
                        <p class="mb-1">{{ __('Root host:') }} <strong>{{ $status->rootDomain }}</strong></p>
                    @else
                        <x-badge variant="secondary">{{ __('Root host not yet determined') }}</x-badge>
                    @endif
                    <dl class="row mt-3 mb-0 small">
                        <dt class="col-5">{{ __('This domain') }}</dt><dd class="col-7">{{ $status->selfDomain }}</dd>
                        <dt class="col-5">{{ __('Source') }}</dt><dd class="col-7">{{ $status->source }}</dd>
                        <dt class="col-5">{{ __('Depth') }}</dt><dd class="col-7">{{ $self?->depth ?? '—' }}</dd>
                    </dl>
                </div>
            </div>
        </div>

        {{-- QC configuration --}}
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <x-icon name="shield-check" size="18" />
                    <h2 class="card-title">{{ __('QC stage') }}</h2>
                </div>
                <div class="card-body">
                    <p class="text-muted small">{{ __('Governs only this tier. When disabled, releases are auto-accepted here and forwarded to the parent — other tiers\' QC still applies.') }}</p>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="ec-qc" wire:click="toggleQc" @checked($qcEnabled) @cannot('enterprise.manage') disabled @endcannot>
                        <label class="form-check-label" for="ec-qc">
                            {{ $qcEnabled ? __('QC enabled at this tier') : __('QC disabled (auto-accept + forward)') }}
                        </label>
                    </div>
                </div>
            </div>
        </div>

        {{-- Parent link --}}
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <x-icon name="arrow-up" size="18" />
                    <h2 class="card-title">{{ __('Parent') }}</h2>
                </div>
                <div class="card-body">
                    @if ($parent)
                        <p class="mb-1"><strong>{{ $parent->remote_domain }}</strong></p>
                        <x-badge variant="success">{{ __('Connected') }}</x-badge>
                    @else
                        <x-badge variant="secondary">{{ __('No parent (top of chain)') }}</x-badge>
                    @endif
                </div>
            </div>
        </div>

        {{-- Connected children --}}
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-header"><x-icon name="arrow-down" size="18" /><h2 class="card-title">{{ __('Connected children') }}</h2></div>
                <div class="card-body p-0">
                    @forelse ($children as $child)
                        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <span>{{ $child->remote_domain }}</span>
                            <x-badge variant="success">{{ __('connected') }}</x-badge>
                        </div>
                    @empty
                        <div class="p-3"><x-empty-state :title="__('No children connected')" :description="__('Children appear here once they complete onboarding.')" icon="users" /></div>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- White-label requests --}}
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-header"><x-icon name="palette" size="18" /><h2 class="card-title">{{ __('White-label requests') }}</h2></div>
                <div class="card-body p-0">
                    @forelse ($pendingRequests as $req)
                        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <span>{{ $req->requested_domain }} <span class="text-muted small">{{ __('from') }} {{ $req->origin_domain }}</span></span>
                            <x-badge variant="warning">{{ $req->status }}</x-badge>
                        </div>
                    @empty
                        <div class="p-3"><x-empty-state :title="__('No pending requests')" icon="palette" /></div>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- Hierarchy --}}
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-header"><x-icon name="git-fork" size="18" /><h2 class="card-title">{{ __('Known nodes') }}</h2></div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>{{ __('Domain') }}</th><th>{{ __('Role') }}</th><th>{{ __('Depth') }}</th></tr></thead>
                        <tbody>
                            @foreach ($nodes as $node)
                                <tr>
                                    <td>{{ $node->domain }} @if ($node->is_self)<x-badge variant="primary">{{ __('this') }}</x-badge>@endif</td>
                                    <td>{{ $node->role }}</td>
                                    <td>{{ $node->depth }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Recent sync --}}
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-header"><x-icon name="refresh-cw" size="18" /><h2 class="card-title">{{ __('Recent release sync') }}</h2></div>
                <div class="card-body p-0">
                    @forelse ($recentReleases as $map)
                        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <span class="text-truncate">{{ $map->submittedByLabel() ?: ('#'.$map->origin_release_id) }}</span>
                            <x-badge variant="secondary">{{ $map->qc_state ?: $map->direction }}</x-badge>
                        </div>
                    @empty
                        <div class="p-3"><x-empty-state :title="__('No releases synced yet')" icon="refresh-cw" /></div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
