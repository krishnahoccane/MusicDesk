<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use Illuminate\Support\Facades\Auth;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseAuditLog;

/**
 * Records enterprise-chain actions to the dedicated audit trail. The actor's name
 * is copied onto the row so the trail stays complete even if the user is later
 * removed. Best-effort: a logging failure never breaks the action it describes.
 */
class EnterpriseAudit
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function log(string $action, string $summary, ?string $peerDomain = null, array $context = []): void
    {
        $user = Auth::user();

        EnterpriseAuditLog::query()->create([
            'action' => $action,
            'summary' => $summary,
            'user_id' => $user?->id,
            'actor_name' => $user?->name,
            'peer_domain' => $peerDomain,
            'context' => $context ?: null,
            'created_at' => now(),
        ]);
    }
}
