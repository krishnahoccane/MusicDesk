<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Local cache of a domain's authorization state. The root / portal is the source
 * of truth; this is what this node currently believes.
 *
 * @property string $domain
 * @property string $kind
 * @property bool $authorized
 * @property bool $authorized_by_root
 */
class EnterpriseDomain extends Model
{
    protected $table = 'enterprise_domains';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'authorized' => 'boolean',
            'authorized_by_root' => 'boolean',
        ];
    }

    public static function isAuthorized(string $domain): bool
    {
        return static::query()->where('domain', $domain)->where('authorized', true)->exists();
    }
}
