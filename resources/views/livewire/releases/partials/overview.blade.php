<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3">
            <div class="card-header">
                <x-icon name="info" size="18" class="text-muted" />
                <h2 class="card-title">{{ __('Details') }}</h2>
            </div>
            <div class="card-body py-2">
                <dl class="ld-dl">
                    <dt>{{ __('Artists') }}</dt>
                    <dd>
                        @forelse ($release->artists as $artist)
                            <a href="{{ route('artists.show', $artist) }}">{{ $artist->name }}</a>
                            <span class="text-muted small">({{ App\Enums\ArtistRole::from($artist->pivot->role)->label() }})</span>@if (! $loop->last), @endif
                        @empty — @endforelse
                    </dd>
                    <dt>{{ __('Type') }}</dt><dd>{{ $release->type->label() }}</dd>
                    <dt>{{ __('Release date') }}</dt><dd>{{ App\Support\Format::date($release->release_date) }}</dd>
                    @if ($release->original_release_date)
                        <dt>{{ __('Original release') }}</dt><dd>{{ App\Support\Format::date($release->original_release_date) }}</dd>
                    @endif
                    <dt>{{ __('Genre') }}</dt><dd>{{ $release->genre?->name ?? '—' }}</dd>
                    <dt>{{ __('Language') }}</dt><dd>{{ $release->language?->name ?? '—' }}</dd>
                    <dt>{{ __('UPC / EAN') }}</dt><dd class="font-monospace">{{ $release->upc ?? '—' }}</dd>
                    <dt>{{ __('Catalogue number') }}</dt><dd>{{ $release->catalog_number ?? '—' }}</dd>
                    <dt>{{ __('Label') }}</dt><dd>{{ $release->label_name ?? '—' }}</dd>
                    <dt>{{ __('© line') }}</dt><dd>{{ $release->c_line ? '© '.$release->c_line : '—' }}</dd>
                    <dt>{{ __('℗ line') }}</dt><dd>{{ $release->p_line ? '℗ '.$release->p_line : '—' }}</dd>
                    @if ($release->submitted_at)
                        <dt>{{ __('Submitted') }}</dt><dd>{{ App\Support\Format::datetime($release->submitted_at) }}</dd>
                    @endif
                    @if ($release->approved_at)
                        <dt>{{ __('Approved') }}</dt><dd>{{ App\Support\Format::datetime($release->approved_at) }}</dd>
                    @endif
                </dl>
            </div>
        </div>
        @if ($release->notes)
            <div class="card">
                <div class="card-header">
                    <x-icon name="sticky-note" size="18" class="text-muted" />
                    <h2 class="card-title">{{ __('Internal notes') }}</h2>
                </div>
                <div class="card-body"><p class="mb-0" style="white-space: pre-line">{{ $release->notes }}</p></div>
            </div>
        @endif
    </div>

    <div class="col-lg-5">
        @if (! $release->trashed())
            <div class="card mb-3">
                <div class="card-header">
                    <x-icon name="shield-check" size="18" class="text-muted" />
                    <h2 class="card-title">{{ __('Quality control') }}</h2>
                    @if ($submission)
                        <x-badge :variant="$submission->status->variant()" class="ms-auto">{{ $submission->status->label() }}</x-badge>
                    @else
                        <x-badge :variant="$release->status->variant()" class="ms-auto">{{ $release->status->label() }}</x-badge>
                    @endif
                </div>
                <div class="card-body">
                    @if ($submission && $submission->status->isOpen())
                        <p class="small text-muted mb-2">
                            {{ __('In quality control (revision :rev).', ['rev' => $submission->revision]) }}
                            @if ($submission->current_step !== null)
                                {{ __('Current step: :step.', ['step' => $submission->stepName($submission->current_step)]) }}
                            @endif
                        </p>
                        @can('qc.view')
                            <a href="{{ route('qc.review', $release) }}" class="btn btn-light btn-sm">{{ __('Open QC review') }} <x-icon name="arrow-right" size="14" /></a>
                        @endcan
                    @elseif ($submission && $submission->status === App\Enums\QcStatus::Approved)
                        <p class="small text-muted mb-2"><x-icon name="circle-check-big" size="15" class="text-success" /> {{ __('Passed quality control and is ready for delivery.') }}</p>
                        @can('qc.view')
                            <a href="{{ route('qc.review', $release) }}" class="small">{{ __('View QC history') }}</a>
                        @endcan
                    @else
                        {{-- Rejected / reverted-to-user / never submitted --}}
                        @if ($submission && in_array($submission->status, [App\Enums\QcStatus::Rejected, App\Enums\QcStatus::Reverted], true))
                            @php($reason = $submission->events()->whereIn('action', ['rejected', 'reverted_user'])->first())
                            <x-alert variant="warning" class="mb-3" :title="$submission->status === App\Enums\QcStatus::Rejected ? __('Changes requested') : __('Returned for corrections')">
                                @if ($reason?->reason) <span style="white-space: pre-line">{{ $reason->reason }}</span> @endif
                            </x-alert>
                        @endif
                        @if ($canSubmit)
                            <button type="button" class="btn btn-primary" wire:click="submit" wire:loading.attr="disabled" wire:target="submit"
                                    wire:confirm="{{ $submission ? __('Resubmit for quality control? It starts again from the first step.') : __('Submit this release for quality control?') }}">
                                <span wire:loading wire:target="submit" class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                                {{ $submission ? __('Resubmit for QC') : __('Submit for quality control') }}
                            </button>
                        @elseif (! $complete)
                            <p class="small text-muted mb-0">{{ __('Complete the checklist below before submitting for quality control.') }}</p>
                        @elseif (! auth()->user()->can('releases.submit'))
                            <p class="small text-muted mb-0">{{ __('You do not have permission to submit releases.') }}</p>
                        @else
                            <p class="small text-muted mb-0">{{ __('This release is ready for delivery.') }}</p>
                        @endif
                    @endif
                </div>
            </div>
        @endif

        <div class="card">
            <div class="card-header">
                <x-icon name="list-checks" size="18" class="text-muted" />
                <h2 class="card-title">{{ __('Release checklist') }}</h2>
                @php($done = collect($checklist)->where('ok', true)->count())
                <span class="small text-muted ms-auto">{{ $done }}/{{ count($checklist) }}</span>
            </div>
            <ul class="list-unstyled mb-0 px-4 py-2">
                @foreach ($checklist as $item)
                    <li class="d-flex align-items-center gap-2 py-1 small">
                        <x-icon :name="$item['ok'] ? 'circle-check-big' : 'circle'" size="16" @class([$item['ok'] ? 'text-success' : 'text-subtle']) />
                        <span @class(['text-muted' => ! $item['ok']])>{{ $item['label'] }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
</div>
