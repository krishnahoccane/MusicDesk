<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use App\Models\Release;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provenance and routing for a release in the enterprise chain. This is the
 * trusted source for the "Submitted By … via https://child-domain" label: the
 * via_domain comes from the authenticated connection the release arrived on,
 * never from any field the submitter supplied.
 *
 * @property ?int $release_id
 * @property ?string $origin_node_uuid
 * @property ?string $origin_domain
 * @property ?int $origin_release_id
 * @property ?int $upstream_release_id
 * @property ?string $upc
 * @property array $isrcs
 * @property ?string $via_domain
 * @property array $hop_path
 */
class EnterpriseReleaseMapping extends Model
{
    protected $table = 'enterprise_release_mappings';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'isrcs' => 'array',
            'hop_path' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class);
    }

    public static function forRelease(int $releaseId): ?self
    {
        return static::query()->where('release_id', $releaseId)->first();
    }

    /** "Name via https://child-domain" — only when the release came from a child. */
    public function submittedByLabel(): ?string
    {
        if (! $this->via_domain) {
            return $this->submitted_by_name;
        }

        $name = $this->submitted_by_name ?: __('Unknown');

        return $name.' '.__('via').' https://'.$this->via_domain;
    }
}
