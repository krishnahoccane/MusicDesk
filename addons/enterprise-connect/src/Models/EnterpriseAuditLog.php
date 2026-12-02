<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only entry in the enterprise audit trail.
 *
 * @property string $action
 * @property string $summary
 * @property ?string $actor_name
 * @property ?string $peer_domain
 * @property ?array $context
 */
class EnterpriseAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'enterprise_audit_logs';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['context' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
