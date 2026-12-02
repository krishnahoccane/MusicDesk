<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-user white-label configuration, set on the user edit page and enforced
 * server-side. A white-label domain is only live once approved by the root
 * (approved_by_root).
 *
 * @property int $user_id
 * @property bool $whitelabel_enabled
 * @property ?string $whitelabel_domain
 * @property bool $qc_module_enabled
 * @property bool $child_whitelabel_enabled
 * @property bool $approved_by_root
 */
class EnterpriseUserSetting extends Model
{
    protected $table = 'enterprise_user_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'whitelabel_enabled' => 'boolean',
            'qc_module_enabled' => 'boolean',
            'child_whitelabel_enabled' => 'boolean',
            'approved_by_root' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** White-label is only active when enabled AND the root has authorized it. */
    public function whitelabelActive(): bool
    {
        return $this->whitelabel_enabled && $this->approved_by_root && filled($this->whitelabel_domain);
    }
}
