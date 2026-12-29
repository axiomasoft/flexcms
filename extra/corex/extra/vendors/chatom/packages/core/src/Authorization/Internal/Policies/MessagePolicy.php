<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Policies;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * Message-level authorization for the HTTP access layer: edit own, delete own vs
 * delete any. Ownership is the sender_id match; the "any" path falls back to the
 * channel-type grant matrix (DeleteAnyMessage) via the shared evaluator, so a
 * moderator may remove a message they did not write.
 *
 * The acting subject is a Actor (chatom is headless), so the methods take the
 * actor explicitly rather than relying on an Authenticatable Gate user.
 *
 * Not final: a space may swap in its own policy via Space::policies(['message' =>
 * CustomMessagePolicy::class]) and reuse the grant logic through parent::. The
 * subclass must itself be `readonly` (PHP only lets a readonly class be extended
 * by another readonly class).
 */
#[Internal]
readonly class MessagePolicy
{
    public function __construct(
        private SenderAuthorization $authorization,
        private ChannelRepository $channels,
    ) {}

    /**
     * Editing a message requires the EditOwnMessage grant and ownership.
     */
    public function update(Actor $actor, Message $message): bool
    {
        if (! $this->owns($actor, $message)) {
            return false;
        }

        return $this->grantHolds($actor, $message, ChannelAction::EditOwnMessage);
    }

    /**
     * Deleting a message: the owner needs DeleteOwnMessage; a non-owner needs
     * DeleteAnyMessage (moderation).
     */
    public function delete(Actor $actor, Message $message): bool
    {
        $action = $this->owns($actor, $message)
            ? ChannelAction::DeleteOwnMessage
            : ChannelAction::DeleteAnyMessage;

        return $this->grantHolds($actor, $message, $action);
    }

    private function owns(Actor $actor, Message $message): bool
    {
        return ActorRef::of($message->sender_type, $message->sender_id)->equals(resolve(ActorDirectory::class)->refOf($actor));
    }

    /**
     * Whether the actor's role in the message's channel is granted the action.
     */
    private function grantHolds(Actor $actor, Message $message, ChannelAction $action): bool
    {
        $space = $this->spaceOf($message);
        $channelId = Values::string($message->getAttribute('channel_id'));

        $channel = $this->channels->find(id: $channelId, space: $space);

        if (! $channel instanceof Channel) {
            return false;
        }

        $member = $this->authorization->memberOf(
            channelId: $channelId,
            userId: resolve(ActorDirectory::class)->refOf($actor),
            space: $space,
        );

        if (! $member instanceof ChannelMember) {
            return false;
        }

        return $this->authorization->allows(
            member: $member,
            action: $action,
            channelType: Values::string($channel->getAttribute('type')),
        );
    }

    private function spaceOf(Message $message): string
    {
        return $message->chatomSpaceId();
    }
}
