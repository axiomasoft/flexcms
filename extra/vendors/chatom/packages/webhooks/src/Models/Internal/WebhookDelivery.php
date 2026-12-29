<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Models\Internal;

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Webhooks\Models\Internal\Concerns\FollowsSpaceKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A single delivery attempt of an event to a webhook endpoint, with retry
 * bookkeeping.
 *
 * @property string|null $lease_token
 * @property Carbon|null $lease_expires_at
 * @property string $endpoint_id
 * @property string|null $event_id
 * @property string|null $destination_revision
 * @property string|null $failure_class
 * @property string $event
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_retry_at
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
class WebhookDelivery extends Model
{
    use FollowsSpaceKeys, HasChatomKey {
        FollowsSpaceKeys::chatomIdStrategyKey insteadof HasChatomKey;
    }

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('webhook_deliveries');
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        /** @var class-string<WebhookEndpoint> $related */
        $related = static::chatomSettings(StorageSettings::class)->model('webhook_endpoint');

        return $this->belongsTo(related: $related, foreignKey: 'endpoint_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'lease_expires_at' => 'datetime',
            'next_retry_at' => 'datetime',
        ];
    }
}
