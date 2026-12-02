<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A credential THIS installation issued to an inbound consumer (a connected
 * child, or a profile API credential). The client secret lives only as a bcrypt
 * hash (shown once at issue, never recoverable); the HMAC secret is encrypted
 * at rest because both sides need it.
 *
 * @property string $client_id
 * @property string $client_secret_hash
 * @property string $hmac_secret
 * @property string $authorized_domain
 * @property ?\Illuminate\Support\Carbon $revoked_at
 */
class EnterpriseCredential extends Model
{
    protected $table = 'enterprise_credentials';

    protected $guarded = [];

    protected $hidden = ['client_secret_hash', 'hmac_secret'];

    protected function casts(): array
    {
        return [
            'hmac_secret' => 'encrypted',
            'last_used_at' => 'datetime',
            'last_rotated_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
