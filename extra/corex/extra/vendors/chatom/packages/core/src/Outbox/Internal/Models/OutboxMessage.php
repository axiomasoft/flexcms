<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Models;

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A transactional-outbox row: a domain event durably staged for dispatch to
 * durable consumer fan-out.
 *
 * @property string $event_id
 * @property string|null $topic
 * @property string $event
 * @property array<string, mixed> $payload
 * @property Carbon $available_at
 * @property Carbon|null $dispatched_at
 * @property int $attempts
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
class OutboxMessage extends Model
{
    use HasChatomKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return static::chatomSettings(StorageSettings::class)->table('outbox');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'available_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
