<?php

namespace App\Models;

use App\Enums\QcStepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record of one step for one submission: its current status and, once decided, who decided
 * it and why.
 */
class QcStepExecution extends Model
{
    protected $fillable = ['qc_submission_id', 'step_index', 'name', 'status', 'decided_by', 'decision', 'reason', 'activated_at', 'decided_at'];

    protected function casts(): array
    {
        return [
            'status' => QcStepStatus::class,
            'step_index' => 'integer',
            'activated_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(QcSubmission::class, 'qc_submission_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }
}
