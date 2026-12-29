<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Authorization\Data\LockedChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageReadLocks
{
    /** @param list<LockedChannel> $lockedChannels No SQL or additional channel locks. */
    public function fromOperation(OperationContext $context, array $lockedChannels): MessageReadLockScope;

    /**
     * Requires an existing space transaction; locks at most 500 channels in canonical order.
     *
     * @param  list<ChannelId>  $channels
     */
    public function forTransaction(SpaceId $space, array $channels): MessageReadLockScope;

    /**
     * Non-operation maintenance only: locks existing channels, including tombstones, in canonical order.
     * Deleted channels have disposition authority only; they are excluded from snapshots and aggregates.
     * Missing channels still fail. Requires an existing matching transaction and at most 500 channels.
     *
     * @param  list<ChannelId>  $channels
     */
    public function forMaintenanceTransaction(SpaceId $space, array $channels): MessageReadLockScope;

    /**
     * Soft-deleted channel IDs captured under maintenance locks; no SQL or message-read authority.
     * Valid only within the originating transaction/frame. Ordinary scopes return an empty list.
     *
     * @return list<ChannelId>
     */
    public function deletedChannels(MessageReadLockScope $scope, SpaceId $space): array;

    /**
     * No SQL, no new locks and no extension of coverage.
     *
     * @param  list<ChannelId>  $channels
     */
    public function assertValid(MessageReadLockScope $scope, SpaceId $space, array $channels): void;

    /**
     * Snapshots at scope acquisition, in canonical channel order; no SQL.
     *
     * @return list<ChannelSnapshot>
     */
    public function channelSnapshots(MessageReadLockScope $scope): array;
}
