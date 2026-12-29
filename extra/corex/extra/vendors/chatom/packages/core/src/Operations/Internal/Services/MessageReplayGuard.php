<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/**
 * Current visibility for a committed message.send replay.
 *
 * Membership is checked before the resource is described, so a removed member
 * learns the same denial as a fresh send. A purged receipt is not_found and
 * does not free the key. A soft-deleted row, or one withheld from the stream
 * (pending, hidden), is a content-free frame: a replay never shows what a read
 * of the message would refuse. This method does not write.
 */
#[Internal]
final readonly class MessageReplayGuard
{
    public function __construct(
        private SenderAuthorization $authorization,
    ) {}

    public function message(
        Space $space,
        Actor $actor,
        string $channelId,
        ?Message $message,
        IdempotencyReceipt $receipt,
    ): Message {
        // The receipt gate replays in a decision frame: the seat is read locked, as committed now.
        $member = $this->authorization->lockedMemberOf(
            channelId: $channelId,
            userId: resolve(ActorDirectory::class)->refOf($actor),
            space: $space->getId(),
        );

        if (! $member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Sender [{$actor->getChatomId()}] is not a member of channel [{$channelId}].",
            );
        }

        if (! $message instanceof Message || $receipt->retention === 'resource_purged') {
            throw MessageNotFoundException::forMessage('Message is not available.');
        }

        if (Values::string($message->getAttribute('channel_id')) !== $channelId) {
            throw MessageNotFoundException::forMessage('Message is not available.');
        }

        if ($message->trashed() || ! MessageVisibility::forActor(resolve(ActorDirectory::class)->refOf($actor), $space->spaceId())->shows($message)) {
            return $this->withoutContent($message);
        }

        return $message;
    }

    private function withoutContent(Message $message): Message
    {
        $copy = $message->replicate();
        $copy->setAttribute($message->getKeyName(), $message->getKey());
        $copy->setAttribute('body', null);
        $copy->setAttribute('content', null);
        $copy->setAttribute('extra_data', null);
        $copy->setAttribute('reaction_summary', null);

        // A send always answers `sent`: a frame never carries the withholding status it would leak.
        $copy->setAttribute('status', MessageStatus::Sent);
        // replicate() drops the timestamps. Without them the mapped view falls back to the Unix epoch.
        $copy->setAttribute('created_at', $message->getAttribute('created_at'));
        $copy->setAttribute('updated_at', $message->getAttribute('updated_at'));

        $copy->exists = true;
        $copy->syncOriginal();

        // The files of a message are read by key, not through a relation: mark the copy so the mapper skips them.
        $copy->setRelation(MessageViewMapper::WITHHELD_RELATION, new Collection);

        return $copy;
    }
}
