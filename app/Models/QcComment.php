<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An internal QC note on a submission (optionally tied to a step). */
class QcComment extends Model
{
    protected $fillable = ['qc_submission_id', 'step_index', 'user_id', 'body'];

    protected function casts(): array
    {
        return ['step_index' => 'integer'];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(QcSubmission::class, 'qc_submission_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
