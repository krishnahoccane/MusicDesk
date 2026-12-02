<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a release's immutable QC audit trail. Rows are only ever inserted; the actor's name
 * is stored on the row so the trail stays complete even if the user is later deleted.
 */
class QcEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['qc_submission_id', 'release_id', 'user_id', 'user_name', 'action', 'step_index', 'from_status', 'to_status', 'reason', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'step_index' => 'integer', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(QcSubmission::class, 'qc_submission_id');
    }

    public function label(): string
    {
        return self::labels()[$this->action] ?? $this->action;
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            'submitted' => __('Release submitted'),
            'workflow_initiated' => __('Workflow started'),
            'step_activated' => __('Step activated'),
            'approved' => __('Step approved'),
            'rejected' => __('Release rejected'),
            'reverted_step' => __('Reverted to an earlier step'),
            'reverted_user' => __('Returned to the submitter'),
            'resubmitted' => __('Release resubmitted'),
            'workflow_restarted' => __('Workflow restarted'),
            'completed' => __('QC completed'),
            'commented' => __('Comment added'),
            'takedown_requested' => __('Takedown requested'),
            'taken_down' => __('Taken down'),
        ];
    }
}
