<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\ReadState\Internal\Data\MarkReadInput;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;

/**
 * Read-state as a cursor, not a row per message. A member carries one
 * last_read_position / last_read_message_id / last_read_at pointer; marking read
 * advances the watermark atomically. Unread and readBy compare commit positions,
 * never wall-clock timestamps.
 */
#[Internal]
final readonly class ReadReceiptService
{
    public function __construct(
        private OperationRunner $runner,
        private OperationStarts $starts,
        private ChannelRepository $channels,
        private MessageRepository $messages,
        private SpaceRegistry $spaces,
    ) {}

    /**
     * Advance a reader's watermark to a message (default: the channel's latest) and
     * reset their unread counter, then fire MessagesRead only on a real advance.
     *
     * When {@see $requestedMessageId} is set but {@see $upTo} is null, the target is
     * treated as unknown and the mark is rejected without substituting the latest.
     */
    public function markRead(
        Channel $channel,
        Actor $reader,
        ?Message $upTo = null,
        ?string $requestedMessageId = null,
    ): void {
        $space = $this->spaceOf($channel);
        $channelId = Values::string($channel->getKey());

        if ($requestedMessageId !== null && ! $upTo instanceof Message) {
            return;
        }

        $target = $this->spaces->get($space);
        $this->runner->run($this->starts->for(
            operation: 'read.mark', space: $target, actor: $reader,
            command: new MarkReadInput(channelId: $channelId, space: $target->getId(), reader: $reader, upToMessageId: $upTo instanceof Message ? Values::string($upTo->getKey()) : null),
            channelType: $channel->type,
        ));
    }

    /**
     * Unread message count for an actor in a channel, computed from their private
     * mark: commit positions after last_read_position, excluding their own,
     * silent and soft-deleted messages. Zero when the actor is not an active member.
     */
    public function unreadCount(Channel $channel, Actor $actor): int
    {
        return $this->unreadCountForActorId($channel, resolve(ActorDirectory::class)->refOf($actor));
    }

    public function unreadCountForActorId(Channel $channel, ActorRef $actorId): int
    {
        $space = $this->spaceOf($channel);
        $channelId = Values::string($channel->getKey());

        $member = $this->channels->memberOf(
            channelId: $channelId,
            userId: $actorId,
            space: $space,
        );

        if (! $member instanceof ChannelMember) {
            return 0;
        }

        return $this->messages->countUnread(
            channelId: $channelId,
            readerId: $actorId,
            afterPosition: $this->cursorPosition($member),
            space: $space,
        );
    }

    /**
     * Total unread across every channel the actor is an active member of, summed
     * from each channel's private mark.
     */
    public function totalUnread(Actor $actor, ?string $space = null): int
    {
        return $this->totalUnreadForActorId(resolve(ActorDirectory::class)->refOf($actor), $space);
    }

    public function totalUnreadForActorId(ActorRef $actorId, ?string $space = null): int
    {
        return $this->channels->totalUnreadForUser(
            userId: $actorId,
            space: $space,
        );
    }

    /**
     * Active members who have read a message — those whose watermark reached at
     * or past its commit position. The sender is excluded.
     *
     * @return Collection<int, ChannelMember>
     */
    public function readBy(Message $message): Collection
    {
        if (! MessageVisibility::stream()->shows($message)) {
            return new Collection([]);
        }

        $channelId = Values::string($message->channel_id);
        $space = $message->chatomSpaceId();
        $rawPosition = $message->getAttribute('position');
        $messagePosition = $rawPosition === null ? null : Values::integer($rawPosition);
        $senderId = ActorRef::of($message->sender_type, $message->sender_id);

        if ($messagePosition === null) {
            return new Collection([]);
        }

        return $this->channels->membersReadThrough(
            channelId: $channelId,
            position: $messagePosition,
            except: $senderId,
            space: $space,
        )->values();
    }

    private function cursorPosition(ChannelMember $member): ?int
    {
        $position = $member->last_read_position;

        return $position === null ? null : Values::integer($position);
    }

    private function spaceOf(Channel $channel): string
    {
        return $channel->chatomSpaceId();
    }
}
