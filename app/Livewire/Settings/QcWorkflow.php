<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\EnforcesLicense;
use App\Models\QcStep;
use App\Models\QcWorkflow as QcWorkflowModel;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Settings → QC Workflow: build and manage the quality-control workflows — their steps, order and
 * assigned reviewers. Workflows in progress are unaffected by edits here because each submission
 * keeps a snapshot of the workflow it started with.
 */
class QcWorkflow extends Component
{
    use EnforcesLicense;

    public ?int $workflowId = null;

    // Workflow fields
    public string $name = '';

    public string $description = '';

    public bool $is_active = true;

    public bool $is_default = false;

    /** Per-step edit buffers, keyed by step id. */
    public array $stepName = [];

    public array $stepDescription = [];

    public array $stepInstructions = [];

    public function mount(): void
    {
        abort_unless(auth()->user()->can('qc.manage'), 403);
        $first = QcWorkflowModel::query()->orderByDesc('is_default')->orderBy('id')->first();
        if ($first) {
            $this->select($first->id);
        }
    }

    protected function guard(): void
    {
        abort_unless(auth()->user()->can('qc.manage'), 403);
        $this->ensureLicenseAllowsWrites();
    }

    protected function workflow(): ?QcWorkflowModel
    {
        return $this->workflowId ? QcWorkflowModel::query()->with('steps.users:id')->find($this->workflowId) : null;
    }

    public function select(int $id): void
    {
        $workflow = QcWorkflowModel::query()->findOrFail($id);
        $this->workflowId = $workflow->id;
        $this->name = $workflow->name;
        $this->description = (string) $workflow->description;
        $this->is_active = $workflow->is_active;
        $this->is_default = $workflow->is_default;
        $this->loadStepBuffers($workflow);
        $this->resetValidation();
    }

    protected function loadStepBuffers(QcWorkflowModel $workflow): void
    {
        $this->stepName = $this->stepDescription = $this->stepInstructions = [];
        foreach ($workflow->steps()->get() as $step) {
            $this->stepName[$step->id] = $step->name;
            $this->stepDescription[$step->id] = (string) $step->description;
            $this->stepInstructions[$step->id] = (string) $step->instructions;
        }
    }

    public function create(): void
    {
        $this->guard();
        $workflow = QcWorkflowModel::query()->create([
            'name' => __('New workflow'), 'is_active' => false, 'is_default' => false, 'created_by' => auth()->id(),
        ]);
        $this->select($workflow->id);
        $this->dispatch('toast', message: __('Workflow created.'), type: 'success');
    }

    public function saveWorkflow(ActivityLogger $activity): void
    {
        $this->guard();
        $workflow = $this->workflow();
        abort_unless($workflow, 404);

        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
        ]);

        if ($this->is_active && $workflow->steps()->count() === 0) {
            $this->addError('name', __('Add at least one step before activating the workflow.'));

            return;
        }

        DB::transaction(function () use ($workflow) {
            if ($this->is_default) {
                QcWorkflowModel::query()->whereKeyNot($workflow->id)->update(['is_default' => false]);
            }
            $workflow->update([
                'name' => trim($this->name), 'description' => trim($this->description) ?: null,
                'is_active' => $this->is_active, 'is_default' => $this->is_default,
            ]);
        });

        $activity->log('qc.workflow_saved', __('Saved QC workflow ":name"', ['name' => $this->name]), $workflow);
        $this->dispatch('toast', message: __('Workflow saved.'), type: 'success');
    }

    public function deleteWorkflow(): void
    {
        $this->guard();
        $workflow = $this->workflow();
        abort_unless($workflow, 404);
        if (\App\Models\QcSubmission::query()->where('qc_workflow_id', $workflow->id)->exists()) {
            $this->dispatch('toast', message: __('This workflow has been used by releases, so it cannot be deleted. Deactivate it instead.'), type: 'danger');

            return;
        }
        $workflow->delete();
        $this->workflowId = null;
        $next = QcWorkflowModel::query()->orderBy('id')->first();
        if ($next) {
            $this->select($next->id);
        }
        $this->dispatch('toast', message: __('Workflow deleted.'), type: 'success');
    }

    // ------------------------------------------------------------ steps

    public function addStep(): void
    {
        $this->guard();
        $workflow = $this->workflow();
        abort_unless($workflow, 404);
        $position = (int) $workflow->steps()->max('position') + 1;
        $workflow->steps()->create(['name' => __('New step'), 'position' => $position]);
        $this->loadStepBuffers($workflow->fresh('steps'));
    }

    public function saveStep(int $stepId): void
    {
        $this->guard();
        $step = $this->ownStep($stepId);
        $name = trim((string) ($this->stepName[$stepId] ?? ''));
        if ($name === '') {
            $this->addError('stepName.'.$stepId, __('A step needs a name.'));

            return;
        }
        $step->update([
            'name' => mb_substr($name, 0, 120),
            'description' => trim((string) ($this->stepDescription[$stepId] ?? '')) ?: null,
            'instructions' => trim((string) ($this->stepInstructions[$stepId] ?? '')) ?: null,
        ]);
        $this->dispatch('toast', message: __('Step saved.'), type: 'success');
    }

    public function duplicateStep(int $stepId): void
    {
        $this->guard();
        $step = $this->ownStep($stepId);
        $workflow = $this->workflow();
        DB::transaction(function () use ($step, $workflow) {
            $workflow->steps()->where('position', '>', $step->position)->increment('position');
            $copy = $workflow->steps()->create([
                'name' => $step->name.' '.__('(copy)'),
                'description' => $step->description,
                'instructions' => $step->instructions,
                'position' => $step->position + 1,
            ]);
            $copy->users()->sync($step->users()->pluck('users.id')->all());
        });
        $this->loadStepBuffers($workflow->fresh('steps'));
    }

    public function deleteStep(int $stepId): void
    {
        $this->guard();
        $this->ownStep($stepId)->delete();
        $this->loadStepBuffers($this->workflow());
    }

    public function moveStep(int $stepId, int $direction): void
    {
        $this->guard();
        $workflow = $this->workflow();
        $steps = $workflow->steps()->get();
        $ids = $steps->pluck('id')->all();
        $i = array_search($stepId, $ids, true);
        $j = $i + ($direction < 0 ? -1 : 1);
        if ($i === false || ! isset($ids[$j])) {
            return;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $this->applyOrder($ids);
    }

    /** @param  list<int>  $orderedIds  from drag-and-drop */
    public function reorder(array $orderedIds): void
    {
        $this->guard();
        $this->applyOrder(array_map('intval', $orderedIds));
    }

    protected function applyOrder(array $ids): void
    {
        $workflow = $this->workflow();
        $valid = $workflow->steps()->pluck('id')->all();
        if (array_diff($ids, $valid) || array_diff($valid, $ids)) {
            return; // ignore a stale order
        }
        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                QcStep::query()->whereKey($id)->update(['position' => $position + 1]);
            }
        });
        $this->loadStepBuffers($workflow->fresh('steps'));
    }

    public function toggleAssignee(int $stepId, int $userId): void
    {
        $this->guard();
        $step = $this->ownStep($stepId);
        if ($step->users()->where('users.id', $userId)->exists()) {
            $step->users()->detach($userId);
        } else {
            $step->users()->attach($userId);
        }
    }

    protected function ownStep(int $stepId): QcStep
    {
        $step = QcStep::query()->findOrFail($stepId);
        abort_unless($step->qc_workflow_id === $this->workflowId, 403);

        return $step;
    }

    public function render(): View
    {
        $workflow = $this->workflow();

        return view('livewire.settings.qc-workflow', [
            'workflows' => QcWorkflowModel::query()->withCount('steps')->orderByDesc('is_default')->orderBy('id')->get(),
            'workflow' => $workflow,
            'steps' => $workflow ? $workflow->steps()->with('users:id,name')->get() : collect(),
            'assignable' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ])->title(__('QC Workflow'))->layoutData(['breadcrumbs' => [
            ['label' => __('Settings'), 'url' => route('settings.index')], ['label' => __('QC Workflow')],
        ]]);
    }
}
