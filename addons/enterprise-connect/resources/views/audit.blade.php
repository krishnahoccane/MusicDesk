<div>
    <x-page-header :title="__('Enterprise audit log')" :subtitle="__('Append-only record of chain operations.')" />

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="card-title">{{ __('Events') }}</h2>
            <select class="form-select form-select-sm w-auto" wire:model.live="action">
                <option value="">{{ __('All actions') }}</option>
                @foreach ($actions as $a)
                    <option value="{{ $a }}">{{ $a }}</option>
                @endforeach
            </select>
        </div>
        <div class="card-body p-0">
            <table class="table mb-0">
                <thead><tr><th>{{ __('When') }}</th><th>{{ __('Action') }}</th><th>{{ __('Summary') }}</th><th>{{ __('Actor') }}</th></tr></thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td class="text-nowrap small">{{ $log->created_at?->diffForHumans() }}</td>
                            <td><code>{{ $log->action }}</code></td>
                            <td>{{ $log->summary }} @if ($log->peer_domain)<span class="text-muted small">({{ $log->peer_domain }})</span>@endif</td>
                            <td>{{ $log->actor_name ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-3"><x-empty-state :title="__('No audit entries')" icon="scroll-text" /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($logs->hasPages())
            <div class="card-body border-top">{{ $logs->links() }}</div>
        @endif
    </div>
</div>
