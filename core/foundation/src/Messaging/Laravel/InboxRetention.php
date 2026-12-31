<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Laravel;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Messaging\Data\ConsumerId;
use FlexCMS\Foundation\Messaging\Internal\MessageEnvelopeMapper;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Explicit consumer-owned cleanup; inbox marks are otherwise retained indefinitely. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class InboxRetention
{
    public function __construct(
        private ConnectionInterface $connection,
        private CurrentWorkScope $current,
        private string $table = ClassicOutboxSchema::RECEIPTS_TABLE,
    ) {}

    /**
     * The consumer must establish that these messages cannot be replayed before forgetting them.
     *
     * @param  list<string>  $messageIds
     */
    public function forget(DataScope $scope, ConsumerId $consumer, string $source, array $messageIds): int
    {
        if ($messageIds === []) {
            return 0;
        }
        unset($source);

        $eventIds = array_map(MessageEnvelopeMapper::toEventId(...), $messageIds);

        return $this->connection->transaction(function () use ($scope, $consumer, $eventIds): int {
            $this->current->assert(scope: $scope, connection: $this->connection);

            return $this->connection->table($this->table)
                ->where('consumer', $consumer->name)
                ->whereIn('event_id', $eventIds)
                ->delete();
        });
    }
}
