<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use LogicException;
use Packman\Attributes\Internal;

/** @phpstan-import-type Authority from TransactionEpochs */
#[Internal]
final readonly class TransactionReadLocks implements MessageReadLocks
{
    public function __construct(private ReadStorage $storage, private TransactionEpochs $epochs, private OperationHandles $handles) {}

    public function fromOperation(OperationContext $context, array $lockedChannels): MessageReadLockScope
    {
        return $this->handles->readScope($context, $lockedChannels);
    }

    public function forTransaction(SpaceId $space, array $channels): MessageReadLockScope
    {
        return $this->acquire($space, $channels, maintenance: false);
    }

    public function forMaintenanceTransaction(SpaceId $space, array $channels): MessageReadLockScope
    {
        return $this->acquire($space, $channels, maintenance: true);
    }

    /** @param list<ChannelId> $channels */
    private function acquire(SpaceId $space, array $channels, bool $maintenance): MessageReadLockScope
    {
        if ($this->epochs->inOperation()) {
            throw new LogicException('Active operations must use fromOperation; no new channel scope is allowed.');
        }
        $ids = $this->ids($channels);
        $connection = $this->storage->transactions->connection($space);

        if ($connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction() || $ids === []) {
            throw new LogicException('Read scopes require an existing matching transaction and nonempty channels.');
        }
        $snapshots = [];
        $deleted = [];
        foreach ($ids as $id) {
            // One key per statement: ORDER BY on a set does not prescribe physical lock acquisition.
            $row = $this->storage->query($space, 'channels')->where('id', $id)->lockForUpdate()->first();

            if ($row === null) {
                throw ChannelNotFoundException::forMessage('A requested channel is missing.');
            }

            if ($row->deleted_at !== null) {
                if (! $maintenance) {
                    throw ChannelNotFoundException::forMessage('A requested channel is deleted.');
                }
                $deleted[] = ChannelId::from($id);
            } else {
                $snapshots[] = SnapshotMapper::channel($space, Values::record((array) $row));
            }
        }

        return $this->epochs->issue($connection, $space, $snapshots, $deleted);
    }

    public function assertValid(MessageReadLockScope $scope, SpaceId $space, array $channels): void
    {
        $ids = $this->ids($channels);

        if ($ids === []) {
            throw new LogicException('Read lock validation requires nonempty channel coverage.');
        }
        $authority = $this->authority($scope, $space);
        $covered = array_map(static fn (ChannelSnapshot $snapshot): string => $snapshot->id->value, $authority['snapshots']);

        if (array_diff($ids, $covered) !== []) {
            throw new LogicException('Read lock scope does not cover the requested channels.');
        }
    }

    public function channelSnapshots(MessageReadLockScope $scope): array
    {
        return $this->authority($scope)['snapshots'];
    }

    public function deletedChannels(MessageReadLockScope $scope, SpaceId $space): array
    {
        return $this->authority($scope, $space)['deleted'];
    }

    /** @return Authority */
    private function authority(MessageReadLockScope $scope, ?SpaceId $space = null): array
    {
        $authority = $this->epochs->validate($scope);
        $space ??= $authority['space'];

        if ($authority['space']->value !== $space->value
            || $authority['connection'] !== $this->storage->transactions->connection($space)) {
            throw new LogicException('Foreign read scope space or connection.');
        }

        return $authority;
    }

    /**
     * @param  list<ChannelId>  $channels
     * @return list<string>
     */
    private function ids(array $channels): array
    {
        ReadInputs::bounded($channels, ChannelId::class);
        $ids = array_values(array_unique(array_map(static fn (ChannelId $channel): string => $channel->value, $channels)));
        sort($ids, SORT_STRING);

        return $ids;
    }
}
