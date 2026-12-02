<div>
    <x-page-header :title="__('QC Workflow')" :subtitle="__('Build the quality-control workflows releases pass through before delivery.')">
        <x-slot:actions>
            <button type="button" class="btn btn-light" wire:click="create"><x-icon name="plus" size="16" /> {{ __('New workflow') }}</button>
        </x-slot:actions>
    </x-page-header>

    <div class="row g-3">
        {{-- Workflow list --}}
        <div class="col-lg-3">
            <div class="card">
                <div class="card-header"><x-icon name="git-fork" size="18" class="text-muted" /><h2 class="card-title">{{ __('Workflows') }}</h2></div>
                <ul class="ld-list">
                    @forelse ($workflows as $w)
                        <li @class(['ld-list__item', 'bg-body-tertiary' => $w->id === $workflowId])>
                            <button type="button" class="btn btn-sm w-100 text-start p-0 border-0 bg-transparent" wire:click="select({{ $w->id }})">
                                <span class="fw-semibold d-block" style="color: var(--ld-heading)">{{ $w->name }}</span>
                                <span class="small text-muted">
                                    {{ trans_choice(':count step|:count steps', $w->steps_count) }}
                                    @if ($w->is_default) · <x-badge variant="accent">{{ __('default') }}</x-badge> @endif
                                    @if (! $w->is_active) · <x-badge>{{ __('off') }}</x-badge> @endif
                                </span>
                            </button>
                        </li>
                    @empty
                        <li class="ld-list__item small text-muted">{{ __('No workflows yet.') }}</li>
                    @endforelse
                </ul>
            </div>
        </div>

        {{-- Editor --}}
        <div class="col-lg-9">
            @if (! $workflow)
                <x-empty-state icon="git-fork" :title="__('No workflow selected')" :description="__('Create a workflow to get started.')" />
            @else
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="wf-name">{{ __('Name') }}</label>
                                <input id="wf-name" wire:model="name" maxlength="120" @class(['form-control', 'is-invalid' => $errors->has('name')])>
                                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="wf-desc">{{ __('Description') }}</label>
                                <input id="wf-desc" wire:model="description" maxlength="500" class="form-control">
                            </div>
                            <div class="col-12 d-flex flex-wrap gap-3">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="wf-active" wire:model="is_active">
                                    <label class="form-check-label" for="wf-active">{{ __('Active') }}</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="wf-default" wire:model="is_default">
                                    <label class="form-check-label" for="wf-default">{{ __('Default (used for new submissions)') }}</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer d-flex justify-content-between">
                        <button type="button" class="btn btn-ghost text-danger" wire:click="deleteWorkflow" wire:confirm="{{ __('Delete this workflow?') }}">{{ __('Delete workflow') }}</button>
                        <button type="button" class="btn btn-primary" wire:click="saveWorkflow">{{ __('Save and publish') }}</button>
                    </div>
                </div>

                {{-- Steps --}}
                <div class="card">
                    <div class="card-header">
                        <x-icon name="list-ordered" size="18" class="text-muted" />
                        <h2 class="card-title">{{ __('Steps') }}</h2>
                        <span class="small text-muted ms-2">{{ __('Drag to reorder, or use the arrows. Steps run top to bottom.') }}</span>
                        <button type="button" class="btn btn-sm btn-light ms-auto" wire:click="addStep"><x-icon name="plus" size="14" /> {{ __('Add step') }}</button>
                    </div>
                    <div class="card-body"
                         x-data="{
                            dragId: null,
                            order() { return [...$el.querySelectorAll('[data-step-id]')].map(e => e.dataset.stepId) },
                            drop(targetId) {
                                if (!this.dragId || this.dragId === targetId) return;
                                const ids = this.order();
                                const from = ids.indexOf(this.dragId), to = ids.indexOf(targetId);
                                ids.splice(to, 0, ids.splice(from, 1)[0]);
                                $wire.reorder(ids);
                                this.dragId = null;
                            }
                         }">
                        @forelse ($steps as $i => $step)
                            <div class="ld-qc-step" wire:key="step-{{ $step->id }}" data-step-id="{{ $step->id }}"
                                 x-on:dragover.prevent="$event.currentTarget.classList.add('is-over')"
                                 x-on:dragleave="$event.currentTarget.classList.remove('is-over')"
                                 x-on:drop.prevent="$event.currentTarget.classList.remove('is-over'); drop('{{ $step->id }}')">
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <span class="ld-qc-step__handle" draggable="true"
                                          x-on:dragstart="dragId = '{{ $step->id }}'; $event.currentTarget.closest('.ld-qc-step').classList.add('is-dragging')"
                                          x-on:dragend="$event.currentTarget.closest('.ld-qc-step').classList.remove('is-dragging')"
                                          title="{{ __('Drag to reorder') }}"><x-icon name="grip-vertical" size="16" /></span>
                                    <span class="ld-qc-step__index">{{ $i + 1 }}</span>
                                    <input wire:model="stepName.{{ $step->id }}" maxlength="120" @class(['form-control', 'is-invalid' => $errors->has('stepName.'.$step->id)]) aria-label="{{ __('Step name') }}">
                                    <div class="d-flex gap-1">
                                        <button type="button" class="btn btn-light btn-sm" wire:click="moveStep({{ $step->id }}, -1)" @disabled($loop->first) aria-label="{{ __('Move up') }}"><x-icon name="arrow-up" size="14" /></button>
                                        <button type="button" class="btn btn-light btn-sm" wire:click="moveStep({{ $step->id }}, 1)" @disabled($loop->last) aria-label="{{ __('Move down') }}"><x-icon name="arrow-down" size="14" /></button>
                                        <button type="button" class="btn btn-light btn-sm" wire:click="duplicateStep({{ $step->id }})" aria-label="{{ __('Duplicate') }}"><x-icon name="copy" size="14" /></button>
                                        <button type="button" class="btn btn-light btn-sm text-danger" wire:click="deleteStep({{ $step->id }})" wire:confirm="{{ __('Delete this step?') }}" aria-label="{{ __('Delete') }}"><x-icon name="trash-2" size="14" /></button>
                                    </div>
                                </div>
                                @error('stepName.'.$step->id) <div class="small text-danger mb-2">{{ $message }}</div> @enderror
                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <label class="form-label small">{{ __('Short description') }}</label>
                                        <input wire:model="stepDescription.{{ $step->id }}" maxlength="255" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small">{{ __('Instructions for reviewers') }}</label>
                                        <textarea wire:model="stepInstructions.{{ $step->id }}" rows="2" class="form-control form-control-sm"></textarea>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label small">{{ __('Assigned reviewers') }}</label>
                                        <div class="d-flex flex-wrap gap-2">
                                            @foreach ($assignable as $u)
                                                @php($on = $step->users->contains('id', $u->id))
                                                <button type="button" wire:click="toggleAssignee({{ $step->id }}, {{ $u->id }})"
                                                        @class(['btn btn-sm', 'btn-primary' => $on, 'btn-light' => ! $on])>
                                                    @if ($on) <x-icon name="check" size="12" /> @endif {{ $u->name }}
                                                </button>
                                            @endforeach
                                            @if ($assignable->isEmpty()) <span class="small text-muted">{{ __('No active users to assign.') }}</span> @endif
                                        </div>
                                        @if ($step->users->isEmpty())
                                            <div class="small text-warning mt-1">{{ __('No reviewers assigned — only administrators can act on this step.') }}</div>
                                        @endif
                                    </div>
                                    <div class="col-12">
                                        <button type="button" class="btn btn-sm btn-light" wire:click="saveStep({{ $step->id }})">{{ __('Save step') }}</button>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <p class="text-muted mb-0">{{ __('No steps yet. Add the first step to build the workflow.') }}</p>
                        @endforelse
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
