<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A quality-control workflow: an ordered list of steps a release passes through before it can be
 * delivered. Workflows can be edited freely; submissions already in progress keep a snapshot of the
 * workflow they started with, so editing a workflow never changes a release mid-review.
 */
class QcWorkflow extends Model
{
    protected $fillable = ['name', 'description', 'is_active', 'is_default', 'created_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_default' => 'boolean'];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(QcStep::class)->orderBy('position')->orderBy('id');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** The workflow new submissions use: the active default, else any active one. */
    public static function current(): ?self
    {
        return self::query()->active()->with('steps.users:id,name')
            ->orderByDesc('is_default')->orderBy('id')->first();
    }

    /** A portable copy of the steps and their reviewer ids, stored on each submission. */
    public function snapshot(): array
    {
        return [
            'workflow_id' => $this->id,
            'name' => $this->name,
            'steps' => $this->steps->values()->map(fn (QcStep $step) => [
                'name' => $step->name,
                'description' => $step->description,
                'instructions' => $step->instructions,
                'user_ids' => $step->users->pluck('id')->values()->all(),
            ])->all(),
        ];
    }
}
