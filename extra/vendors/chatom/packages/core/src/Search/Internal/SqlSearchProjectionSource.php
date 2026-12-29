<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Search\SearchProjectionSource;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\KeyShape;
use Chatom\Support\Internal\Values;
use LogicException;
use Packman\Attributes\Internal;

/** Current authoritative repair input. Locks channel before message; returns no ORM/query objects. */
#[Internal]
final readonly class SqlSearchProjectionSource implements SearchProjectionSource
{
    public function __construct(private ReadStorage $storage, private SpaceTransactions $transactions) {}

    public function find(SpaceId $space, MessageId $id): ?MessageSnapshot
    {
        if ($this->transactions->connection($space)->transactionLevel() < 1) {
            throw new LogicException('SEARCH_PROJECTION_TRANSACTION_REQUIRED');
        }
        $strategy = $this->storage->spaces->get($space)->idStrategyKey();

        if (! KeyShape::accepts($strategy, $id->value)) {
            return null;
        }
        $boundId = KeyShape::bind($strategy, $id->value);
        $channel = $this->storage->query($space, 'messages')->where('id', $boundId)->value('channel_id');

        if ($channel === null) {
            return null;
        }
        $boundChannel = KeyShape::bind($strategy, Values::string($channel));

        if ($this->storage->query($space, 'channels')->where('id', $boundChannel)->whereNull('deleted_at')->lockForUpdate()->first(['id']) === null) {
            return null;
        }
        $row = $this->storage->query($space, 'messages')->where('id', $boundId)->where('channel_id', $boundChannel)->whereNull('deleted_at')->lockForUpdate()->first();

        return $row === null ? null : SnapshotMapper::message(Values::record((array) $row));
    }
}
