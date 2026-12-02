<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt-tracked delivery of an event to an endpoint. Unique on
 * (endpoint_id, event_id), so an event reaches an endpoint at most once; retries
 * with backoff advance attempts + next_attempt_at until delivered or dead.
 *
 * @property int $endpoint_id
 * @property int $event_id
 * @property string $event_uuid
 * @property int $sequence
 * @property string $status
 * @property int $attempts
 */
class EnterpriseWebhookDelivery extends Model
{
    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    public const DEAD = 'dead';

    protected $table = 'enterprise_webhook_deliveries';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'attempts' => 'integer',
            'last_status_code' => 'integer',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(EnterpriseWebhookEndpoint::class, 'endpoint_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(EnterpriseWebhookEvent::class, 'event_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::PENDING, self::FAILED], true);
    }
}
