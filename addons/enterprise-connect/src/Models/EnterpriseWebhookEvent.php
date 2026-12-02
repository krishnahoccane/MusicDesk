<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An immutable record of something that happened, ready to be delivered to
 * subscribers. event_id is the globally-unique idempotency key; sequence is a
 * per-installation monotonic counter that preserves ordering. An event marked
 * received arrived from elsewhere and is never re-emitted (loop prevention).
 *
 * @property string $event_id
 * @property int $sequence
 * @property string $type
 * @property int $version
 * @property ?array $payload
 * @property ?string $source_domain
 * @property bool $received
 */
class EnterpriseWebhookEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'enterprise_webhook_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sequence' => 'integer',
            'version' => 'integer',
            'received' => 'boolean',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(EnterpriseWebhookDelivery::class, 'event_id');
    }
}
