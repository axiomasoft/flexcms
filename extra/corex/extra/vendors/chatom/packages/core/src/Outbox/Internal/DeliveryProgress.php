<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryId;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use LogicException;
use Packman\Attributes\Internal;

/** Internal fanout checkpoint storage. Payload, scope and content hash are never rewritten. */
#[Internal]
final readonly class DeliveryProgress
{
    public function __construct(private SpaceTransactions $transactions, private SpaceDefinitions $spaces) {}

    /**
     * Caller must verify strict native-key cursor advancement in the same page transaction.
     * Settlement verifies that advancement before accepting continued().
     *
     * @param  array<string, mixed>  $progress
     */
    public function store(SpaceId $space, DeliveryId $deliveryId, string $leaseToken, array $progress): bool
    {
        $connection = $this->transactions->connection($space);

        if ($connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new LogicException('DELIVERY_TRANSACTION_REQUIRED');
        }

        $cursor = $progress['last_member_id'] ?? null;

        if (array_keys($progress) !== ['last_member_id'] || (! is_string($cursor) && ! is_int($cursor)) || (string) $cursor === '') {
            throw new LogicException('DELIVERY_PROGRESS_INVALID');
        }
        $strategy = IdStrategy::from($this->spaces->get($space)->idStrategyKey());

        if ($strategy === IdStrategy::Bigint && preg_match('/^(?:0|[1-9][0-9]*)$/D', (string) $cursor) !== 1) {
            throw new LogicException('DELIVERY_PROGRESS_INVALID');
        }
        $driver = $connection->getDriverName();
        $old = match ($driver) {
            'pgsql' => "(progress->>'last_member_id')",
            'mysql' => "JSON_UNQUOTE(JSON_EXTRACT(progress, '$.last_member_id'))",
            default => "json_extract(progress, '$.last_member_id')",
        };
        $type = match (true) {
            $strategy === IdStrategy::Bigint => $driver === 'mysql' ? 'DECIMAL(20,0)' : 'BIGINT',
            $strategy === IdStrategy::Uuid7 && $driver === 'pgsql' => 'UUID',
            $driver === 'mysql' => 'CHAR',
            default => 'TEXT',
        };

        return $connection->table(DeliveryStorage::table($this->spaces, $space))
            ->where('delivery_id', $deliveryId->value)->where('originating_space', $space->value)
            ->where('consumer_key', 'core.push.fanout')->where('status', DeliveryRowStatus::Leased->value)
            ->where('lease_token', $leaseToken)->where('leased_until', '>', DeliveryClock::now($connection))
            ->whereNull('cancel_requested_at')
            ->where(fn (Builder $query) => $query->whereNull('progress')->orWhereRaw("CAST(? AS {$type}) > CAST({$old} AS {$type})", [(string) $cursor]))
            ->update(['progress' => DeliveryJson::encode($progress), 'attempts' => 0, 'updated_at' => DeliveryClock::now($connection)]) === 1;
    }
}
