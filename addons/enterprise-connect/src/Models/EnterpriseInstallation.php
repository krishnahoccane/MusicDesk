<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A node in the enterprise chain as this installation knows it. Exactly one row
 * is is_self. Cross-installation identity is the opaque node_uuid (the other
 * install's installation id) + normalized domain, never a cross-database FK.
 *
 * @property string $node_uuid
 * @property string $domain
 * @property string $role
 * @property bool $is_self
 * @property bool $is_root
 * @property int $depth
 * @property ?string $root_domain
 * @property ?string $root_source
 */
class EnterpriseInstallation extends Model
{
    protected $table = 'enterprise_installations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_self' => 'boolean',
            'is_root' => 'boolean',
            'depth' => 'integer',
            'meta' => 'array',
            'last_seen_at' => 'datetime',
        ];
    }

    public function scopeSelf($query)
    {
        return $query->where('is_self', true);
    }

    public static function selfNode(): ?self
    {
        return static::query()->self()->first();
    }
}
