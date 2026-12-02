<?php

namespace App\Models;

use App\Enums\QcStatus;
use App\Enums\QcStepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * One revision of a release going through a QC workflow. Resubmitting a rejected or reverted
 * release creates a new submission (a higher revision); earlier submissions stay as history.
 */
class QcSubmission extends Model
{
    protected $fillable = [
        'release_id', 'qc_workflow_id', 'revision', 'status', 'reverted_to',
        'workflow_snapshot', 'current_step', 'submitted_by', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => QcStatus::class,
            'workflow_snapshot' => 'array',
            'revision' => 'integer',
            'current_step' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class)->withTrashed();
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(QcWorkflow::class, 'qc_workflow_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function executions(): HasMany
    {
        return $this->hasMany(QcStepExecution::class)->orderBy('step_index');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(QcComment::class)->latest();
    }

    public function events(): HasMany
    {
        return $this->hasMany(QcEvent::class)->orderByDesc('id');
    }

    /** The step definitions from the frozen snapshot. @return list<array<string, mixed>> */
    public function snapshotSteps(): array
    {
        return array_values(($this->workflow_snapshot['steps'] ?? []));
    }

    public function stepName(int $index): string
    {
        return (string) ($this->snapshotSteps()[$index]['name'] ?? __('Step :n', ['n' => $index + 1]));
    }

    /** @return list<int> reviewer ids assigned to a step in the snapshot */
    public function assignedTo(int $index): array
    {
        return array_values(array_map('intval', $this->snapshotSteps()[$index]['user_ids'] ?? []));
    }

    public function activeExecution(): ?QcStepExecution
    {
        if ($this->current_step === null) {
            return null;
        }

        return $this->executions->firstWhere('step_index', $this->current_step)
            ?? $this->executions()->where('step_index', $this->current_step)->first();
    }

    /** True while a reviewer still needs to act (and it has not been reverted to the user). */
    public function awaitsReview(): bool
    {
        return $this->status === QcStatus::InProgress
            || ($this->status === QcStatus::Reverted && $this->reverted_to === 'step');
    }

    /** Which sidebar section this submission's release belongs to. */
    public function section(): string
    {
        return match (true) {
            $this->status === QcStatus::Approved => 'approved',
            $this->status === QcStatus::Rejected => 'rejected',
            $this->status === QcStatus::Reverted => 'reverted',
            default => 'queue',
        };
    }

    /** @return Collection<int, QcStepExecution> */
    public function timeline(): Collection
    {
        return $this->executions->sortBy('step_index')->values();
    }
}
