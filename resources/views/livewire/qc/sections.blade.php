<div>
    <x-page-header :title="$title" :subtitle="$description" />

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <x-icon :name="$icon" size="18" class="text-muted" />
            <h2 class="card-title">{{ $title }}</h2>
            <span class="ld-badge ms-1">{{ $count }}</span>
            <div class="ms-auto d-flex flex-wrap gap-2">
                <div class="input-icon">
                    <x-icon name="search" size="16" />
                    <input type="search" wire:model.live.debounce.400ms="search" class="form-control form-control-sm" placeholder="{{ __('Search title, UPC, artist…') }}" style="min-width: 220px" aria-label="{{ __('Search') }}">
                </div>
                <select wire:model.live="sort" class="form-select form-select-sm" style="width: auto" aria-label="{{ __('Sort') }}">
                    <option value="recent">{{ __('Most recent') }}</option>
                    <option value="oldest">{{ __('Oldest first') }}</option>
                    <option value="title">{{ __('Title') }}</option>
                </select>
            </div>
        </div>

        @if ($releases->isEmpty())
            <x-empty-state :icon="$icon" :title="__('Nothing here')" :description="$description" />
        @else
            <div class="table-responsive">
                <table class="table ld-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('Release') }}</th>
                            <th>{{ __('Label') }}</th>
                            <th>{{ __('Submitted by') }}</th>
                            @if ($section === 'queue' || $section === 'reverted')
                                <th>{{ __('Current step') }}</th>
                                <th>{{ __('In step for') }}</th>
                            @elseif ($section === 'takedown')
                                <th>{{ __('Takedown') }}</th>
                            @else
                                <th>{{ __('Status') }}</th>
                            @endif
                            <th class="text-end"><span class="visually-hidden">{{ __('Open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($releases as $release)
                            @php($sub = $release->latestQcSubmission)
                            @php($qcRoute = in_array($section, ['drafts', 'takedown'], true) ? route('releases.show', $release) : route('qc.review', $release))
                            <tr wire:key="qc-{{ $release->id }}">
                                <td>
                                    <a href="{{ $qcRoute }}" class="d-flex align-items-center gap-2 text-decoration-none">
                                        <x-release-artwork :release="$release" size="40" />
                                        <span class="min-w-0">
                                            <span class="fw-semibold d-block text-truncate" style="color: var(--ld-heading); max-width: 320px">{{ $release->displayTitle() }}</span>
                                            <span class="small text-muted d-block text-truncate" style="max-width: 320px">{{ $release->artistLine() ?: __('No artist') }}</span>
                                        </span>
                                    </a>
                                </td>
                                <td class="small text-muted">{{ $release->label?->name ?? $release->label_name ?? '—' }}</td>
                                <td class="small text-muted">{{ $sub?->submitter?->name ?? '—' }}</td>
                                @if ($section === 'queue' || $section === 'reverted')
                                    <td>
                                        @if ($sub && $sub->current_step !== null)
                                            <span class="small">{{ $sub->stepName($sub->current_step) }}</span>
                                            <span class="small text-muted d-block">{{ __('Step :n of :total', ['n' => $sub->current_step + 1, 'total' => count($sub->snapshotSteps())]) }}</span>
                                        @elseif ($sub && $sub->reverted_to === 'user')
                                            <x-badge variant="warning">{{ __('With the submitter') }}</x-badge>
                                        @else — @endif
                                    </td>
                                    <td class="small text-muted">
                                        {{ $sub?->activeExecution()?->activated_at?->diffForHumans(null, true) ?? '—' }}
                                    </td>
                                @elseif ($section === 'takedown')
                                    <td><x-badge variant="warning">{{ trans_choice(':count store|:count stores', $release->active_takedowns_count, ['count' => $release->active_takedowns_count]) }}</x-badge></td>
                                @else
                                    <td>@if ($sub) <x-badge :variant="$sub->status->variant()">{{ $sub->status->label() }}</x-badge> @else <x-badge>{{ $release->status->label() }}</x-badge> @endif</td>
                                @endif
                                <td class="text-end">
                                    <a href="{{ $qcRoute }}" class="btn btn-sm btn-light">{{ in_array($section, ['drafts', 'takedown'], true) ? __('Open') : __('Review') }} <x-icon name="arrow-right" size="14" /></a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-body">{{ $releases->links() }}</div>
        @endif
    </div>
</div>
