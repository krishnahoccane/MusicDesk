<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A request to white-label a child domain, propagated up the chain to the root
 * for central approval. hop_path records the node uuids it has passed through so
 * a cycle cannot form.
 *
 * @property string $request_uuid
 * @property string $requested_domain
 * @property string $origin_domain
 * @property string $status
 * @property array $hop_path
 */
class EnterpriseWhitelabelRequest extends Model
{
    protected $table = 'enterprise_whitelabel_requests';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'hop_path' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }
}
