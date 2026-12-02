<div>
    {{-- Header --}}
    <div class="card mb-4">
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <x-release-artwork :release="$release" size="80" />
            <div class="flex-grow-1 min-w-0">
                <h1 class="ld-page-header__title mb-1 text-break">{{ $release->displayTitle() }}</h1>
                <div class="text-muted mb-2">{{ $release->artistLine() ?: __('No artist yet') }}</div>
                <div class="d-flex flex-wrap align-items-center gap-2 small text-muted">
                    @if ($submission)
                        <x-badge :variant="$submission->status->variant()">{{ $submission->status->label() }}</x-badge>
                        <span>&middot; {{ __('Revision :n', ['n' => $submission->revision]) }}</span>
                    @else
                        <x-badge>{{ $release->status->label() }}</x-badge>
                    @endif
                    @if ($submission?->submitter) <span>&middot; {{ __('by :name', ['name' => $submission->submitter->name]) }}</span> @endif
                    @if ($submission?->started_at) <span>&middot; {{ App\Support\Format::datetime($submission->started_at) }}</span> @endif
                </div>
            </div>
            <a href="{{ route('releases.show', $release) }}" class="btn btn-light"><x-icon name="disc-3" size="16" /> {{ __('Release page') }}</a>
        </div>
    </div>

    @if (! $submission)
        <x-alert variant="info">{{ __('This release has not been submitted for quality control yet.') }}</x-alert>
    @else
        <div class="row g-3">
            {{-- Left: workflow timeline + release details --}}
            <div class="col-lg-7">
                <div class="card mb-3">
                    <div class="card-header">
                        <x-icon name="git-pull-request-arrow" size="18" class="text-muted" />
                        <h2 class="card-title">{{ __('Workflow progress') }}</h2>
                    </div>
                    <div class="card-body">
                        <ol class="ld-qc-timeline">
                            @foreach ($steps as $exec)
                                @php($assigned = $submission->assignedTo($exec->step_index))
                                <li @class(['is-active' => $exec->status === App\Enums\QcStepStatus::Active])>
                                    <span class="ld-qc-timeline__dot ld-qc-timeline__dot--{{ $exec->status->value }}">
                                        @if ($exec->status === App\Enums\QcStepStatus::Approved) <x-icon name="check" size="14" />
                                        @elseif ($exec->status === App\Enums\QcStepStatus::Rejected) <x-icon name="x" size="14" />
                                        @else {{ $exec->step_index + 1 }} @endif
                                    </span>
                                    <div class="ld-qc-timeline__body">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <span class="fw-semibold" style="color: var(--ld-heading)">{{ $exec->name }}</span>
                                            <x-badge :variant="$exec->status->variant()">{{ $exec->status->label() }}</x-badge>
                                        </div>
                                        @php($desc = $submission->snapshotSteps()[$exec->step_index]['instructions'] ?? null)
                                        @if ($desc && $exec->status === App\Enums\QcStepStatus::Active)
                                            <div class="small text-muted mt-1" style="white-space: pre-line">{{ $desc }}</div>
                                        @endif
                                        <div class="small text-muted mt-1">
                                            {{ __('Reviewers:') }}
                                            @forelse ($assigned as $id)
                                                {{ $names[$id] ?? __('User #:id', ['id' => $id]) }}@if (! $loop->last), @endif
                                            @empty <span class="fst-italic">{{ __('none assigned') }}</span> @endforelse
                                        </div>
                                        @if ($exec->decided_at)
                                            <div class="small text-muted mt-1">
                                                {{ $exec->decider?->name ?? '—' }} · {{ App\Support\Format::datetime($exec->decided_at) }}
                                                @if ($exec->reason) <div class="mt-1" style="white-space: pre-line">“{{ $exec->reason }}”</div> @endif
                                            </div>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <x-icon name="info" size="18" class="text-muted" />
                        <h2 class="card-title">{{ __('Release information') }}</h2>
                    </div>
                    <div class="card-body py-2">
                        <dl class="ld-dl">
                            <dt>{{ __('Type') }}</dt><dd>{{ $release->type->label() }}</dd>
                            <dt>{{ __('Release date') }}</dt><dd>{{ App\Support\Format::date($release->release_date) }}</dd>
                            <dt>{{ __('Genre') }}</dt><dd>{{ $release->genre?->name ?? '—' }}</dd>
                            <dt>{{ __('Language') }}</dt><dd>{{ $release->language?->name ?? '—' }}</dd>
                            <dt>{{ __('UPC / EAN') }}</dt><dd class="font-monospace">{{ $release->upc ?? '—' }}</dd>
                            <dt>{{ __('Label') }}</dt><dd>{{ $release->label_name ?? '—' }}</dd>
                            <dt>{{ __('© / ℗') }}</dt><dd>{{ $release->c_line ? '© '.$release->c_line : '' }} {{ $release->p_line ? '℗ '.$release->p_line : '' }}</dd>
                            <dt>{{ __('Tracks') }}</dt><dd>{{ $release->tracks->count() }}</dd>
                        </dl>
                        <a href="{{ route('releases.show', ['release' => $release, 'tab' => 'tracks']) }}" class="small">{{ __('Open tracks and audio') }} <x-icon name="arrow-right" size="12" /></a>
                    </div>
                </div>
            </div>

            {{-- Right: actions + comments + audit --}}
            <div class="col-lg-5">
                @if ($canAct)
                    <div class="card mb-3">
                        <div class="card-header">
                            <x-icon name="gavel" size="18" class="text-muted" />
                            <h2 class="card-title">{{ __('Your review') }}</h2>
                        </div>
                        <div class="card-body">
                            @if ($pendingAction === 'reject' || $pendingAction === 'revert_user')
                                <label class="form-label">{{ $pendingAction === 'reject' ? __('Why is this rejected?') : __('What must the submitter correct?') }}</label>
                                <textarea wire:model="reason" rows="4" maxlength="3000" @class(['form-control mb-2', 'is-invalid' => $errors->has('reason')])></textarea>
                                @error('reason') <div class="invalid-feedback mb-2">{{ $message }}</div> @enderror
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-danger" wire:click="{{ $pendingAction === 'reject' ? 'reject' : 'revertToUser' }}">
                                        {{ $pendingAction === 'reject' ? __('Reject release') : __('Return to submitter') }}
                                    </button>
                                    <button type="button" class="btn btn-light" wire:click="cancel">{{ __('Cancel') }}</button>
                                </div>
                            @elseif ($pendingAction === 'revert_step')
                                <label class="form-label">{{ __('Revert to step') }}</label>
                                <select wire:model="revertTarget" @class(['form-select mb-2', 'is-invalid' => $errors->has('revertTarget')])>
                                    <option value="">{{ __('Choose a step…') }}</option>
                                    @foreach ($steps as $exec)
                                        @if ($exec->step_index < $submission->current_step)
                                            <option value="{{ $exec->step_index }}">{{ __('Step :n — :name', ['n' => $exec->step_index + 1, 'name' => $exec->name]) }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                @error('revertTarget') <div class="invalid-feedback d-block mb-2">{{ $message }}</div> @enderror
                                <label class="form-label">{{ __('Reason and instructions') }}</label>
                                <textarea wire:model="reason" rows="3" maxlength="3000" @class(['form-control mb-2', 'is-invalid' => $errors->has('reason')])></textarea>
                                @error('reason') <div class="invalid-feedback mb-2">{{ $message }}</div> @enderror
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-warning" wire:click="revertToStep">{{ __('Revert') }}</button>
                                    <button type="button" class="btn btn-light" wire:click="cancel">{{ __('Cancel') }}</button>
                                </div>
                            @else
                                <p class="small text-muted">{{ __('You are a reviewer for the “:step” step.', ['step' => $submission->stepName($submission->current_step)]) }}</p>
                                <div class="d-flex flex-wrap gap-2">
                                    <button type="button" class="btn btn-primary" wire:click="approve" wire:confirm="{{ __('Approve this step?') }}"><x-icon name="check" size="16" /> {{ __('Approve step') }}</button>
                                    <button type="button" class="btn btn-light text-danger" wire:click="start('reject')">{{ __('Reject') }}</button>
                                    @if ($submission->current_step > 0)
                                        <button type="button" class="btn btn-light" wire:click="start('revert_step')">{{ __('Revert to step') }}</button>
                                    @endif
                                    <button type="button" class="btn btn-light" wire:click="start('revert_user')">{{ __('Return to submitter') }}</button>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                @if ($canResubmit)
                    <div class="card mb-3 border-warning">
                        <div class="card-body">
                            @php($lastReason = $events->first(fn ($e) => in_array($e->action, ['rejected', 'reverted_user'], true)))
                            <div class="fw-semibold mb-1" style="color: var(--ld-heading)">{{ $submission->status === App\Enums\QcStatus::Rejected ? __('This release was rejected') : __('Corrections requested') }}</div>
                            @if ($lastReason?->reason)
                                <p class="small mb-2" style="white-space: pre-line">{{ $lastReason->reason }}</p>
                            @endif
                            <p class="small text-muted">{{ __('Edit the release, then resubmit. Quality control starts again from the first step.') }}</p>
                            <div class="d-flex gap-2">
                                @can('update', $release)
                                    <a href="{{ route('releases.edit', $release) }}" class="btn btn-light"><x-icon name="pencil" size="16" /> {{ __('Edit release') }}</a>
                                @endcan
                                @can('releases.submit')
                                    <button type="button" class="btn btn-primary" wire:click="resubmit" wire:confirm="{{ __('Resubmit this release for quality control?') }}">{{ __('Resubmit') }}</button>
                                @endcan
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Internal comments --}}
                <div class="card mb-3">
                    <div class="card-header">
                        <x-icon name="message-square" size="18" class="text-muted" />
                        <h2 class="card-title">{{ __('Internal comments') }}</h2>
                    </div>
                    <div class="card-body">
                        @if (auth()->user()->can('qc.review') || auth()->user()->can('qc.manage'))
                            <div class="mb-3">
                                <textarea wire:model="comment" rows="2" maxlength="3000" placeholder="{{ __('Add a note for the QC team…') }}" @class(['form-control', 'is-invalid' => $errors->has('comment')])></textarea>
                                @error('comment') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                <button type="button" class="btn btn-sm btn-light mt-2" wire:click="addComment">{{ __('Add comment') }}</button>
                            </div>
                        @endif
                        @forelse ($comments as $c)
                            <div class="border-top pt-2 mt-2 small">
                                <div class="d-flex justify-content-between">
                                    <span class="fw-semibold">{{ $c->user?->name ?? '—' }}</span>
                                    <span class="text-muted">{{ $c->created_at->diffForHumans() }}</span>
                                </div>
                                <div class="text-muted" style="white-space: pre-line">{{ $c->body }}</div>
                            </div>
                        @empty
                            <p class="small text-muted mb-0">{{ __('No comments yet.') }}</p>
                        @endforelse
                    </div>
                </div>

                {{-- Audit trail --}}
                <div class="card">
                    <div class="card-header">
                        <x-icon name="history" size="18" class="text-muted" />
                        <h2 class="card-title">{{ __('Audit history') }}</h2>
                        @if ($history->count() > 1) <span class="small text-muted ms-auto">{{ trans_choice(':count revision|:count revisions', $history->count()) }}</span> @endif
                    </div>
                    <ul class="ld-list">
                        @foreach ($events as $event)
                            <li class="ld-list__item flex-column align-items-start gap-0 py-2">
                                <div class="small">
                                    <span class="fw-semibold">{{ $event->label() }}</span>
                                    @if ($event->step_index !== null) <span class="text-muted">· {{ $submission->stepName($event->step_index) }}</span> @endif
                                </div>
                                <div class="small text-muted">
                                    {{ $event->user_name ?? $event->user?->name ?? __('System') }} · {{ $event->created_at?->diffForHumans() }}
                                </div>
                                @if ($event->reason) <div class="small mt-1" style="white-space: pre-line">“{{ $event->reason }}”</div> @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>
    @endif
</div>
