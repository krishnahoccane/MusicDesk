<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One step of a QC workflow, with the reviewers assigned to it.
 */
class QcStep extends Model
{
    protected $fillable = ['qc_workflow_id', 'name', 'description', 'instructions', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(QcWorkflow::class, 'qc_workflow_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'qc_step_user')->orderBy('name');
    }
}
