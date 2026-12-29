<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageStreamCursor;
use Chatom\Messages\Data\OwnedMessageMetric;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageStreamAggregates
{
    /**
     * @param  list<ChannelId>  $channels
     * @return array<string, int>
     */
    public function counts(SpaceId $space, array $channels, MessageReadConsistency $consistency = MessageReadConsistency::Snapshot, ?MessageReadLockScope $locks = null): array;

    public function ordinal(SpaceId $space, ChannelId $channel, MessageId $message): ?int;

    /** Cursor at a currently visible 1-based ordinal, or null if absent. */
    public function cursorAtOrdinal(SpaceId $space, ChannelId $channel, int $ordinal): ?MessageStreamCursor;

    /**
     * Visible counts after each channel's immutable created-at/id watermark, in one batch.
     *
     * @param  array<string, MessageStreamCursor|null>  $cursors  channel id => cursor (null means unread)
     * @return array<string, int>
     */
    public function countsAfterCursors(SpaceId $space, array $cursors, ?ActorRef $viewer = null): array;

    /**
     * @param  list<MessageReferenceId>  $references
     * @return list<MessageId>
     */
    public function visibleIds(SpaceId $space, array $references, MessageReadConsistency $consistency = MessageReadConsistency::Snapshot, ?MessageReadLockScope $locks = null): array;

    /**
     * @param  list<ChannelId>  $channels
     * @return array<string, int>
     */
    public function sumOwnedMetric(Builder $ownedRows, SpaceId $space, array $channels, OwnedMessageMetric $metric, MessageReadConsistency $consistency = MessageReadConsistency::Snapshot, ?MessageReadLockScope $locks = null): array;
}
