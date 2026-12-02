<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A connection to another node. "to_parent" is this child's single link to its
 * immediate parent (parent endpoint + the credentials the parent issued to us,
 * encrypted because we present them). "from_child" is a parent's record of a
 * connected child, linked to the credential we issued it.
 *
 * @property string $direction
 * @property string $remote_domain
 * @property ?string $remote_node_uuid
 * @property ?string $parent_endpoint
 * @property ?string $client_id
 * @property ?string $client_secret
 * @property ?string $hmac_secret
 * @property string $status
 */
class EnterpriseConnection extends Model
{
    public const TO_PARENT = 'to_parent';

    public const FROM_CHILD = 'from_child';

    protected $table = 'enterprise_connections';

    protected $guarded = [];

    protected $hidden = ['client_secret', 'hmac_secret'];

    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'hmac_secret' => 'encrypted',
            'meta' => 'array',
            'depth' => 'integer',
            'connected_at' => 'datetime',
            'last_check_in_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(EnterpriseCredential::class, 'credential_id');
    }

    public function scopeToParent($query)
    {
        return $query->where('direction', self::TO_PARENT);
    }

    public function scopeChildren($query)
    {
        return $query->where('direction', self::FROM_CHILD);
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected' && $this->revoked_at === null;
    }

    /** The current, non-revoked parent connection for this installation, if any. */
    public static function parent(): ?self
    {
        return static::query()->toParent()->where('status', 'connected')->whereNull('revoked_at')->first();
    }
}
