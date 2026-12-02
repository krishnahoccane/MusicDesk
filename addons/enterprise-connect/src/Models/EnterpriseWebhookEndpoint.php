<?php

namespace LabelDesk\Addons\EnterpriseConnect\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A webhook subscriber: an HTTPS URL, its HMAC signing secret (encrypted at rest)
 * and the event types it wants (null/empty = every type).
 *
 * @property string $url
 * @property string $secret
 * @property ?array $events
 * @property bool $active
 */
class EnterpriseWebhookEndpoint extends Model
{
    protected $table = 'enterprise_webhook_endpoints';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'events' => 'array',
            'active' => 'boolean',
            'last_delivered_at' => 'datetime',
            'last_failed_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(EnterpriseWebhookDelivery::class, 'endpoint_id');
    }

    /** Does this endpoint want the given event type? */
    public function wants(string $type): bool
    {
        $events = $this->events ?? [];

        return $events === [] || in_array($type, $events, true);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
