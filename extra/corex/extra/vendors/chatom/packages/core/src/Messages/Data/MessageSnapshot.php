<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use DateTimeImmutable;
use Packman\Attributes\Api;

/** Trusted state; possession does not authorize displaying the message. */
#[Api(since: '1.0')]
final readonly class MessageSnapshot
{
    public function __construct(
        public MessageId $id,
        public ChannelId $channel,
        public ActorRef $sender,
        public MessageType $type,
        public MessageStatus $status,
        public MessageDocument $content,
        public string $body,
        public bool $silent,
        public ?MessageId $parent,
        public ?MessageId $threadRoot,
        public ?MessageId $replyTo,
        public int $position,
        public int $revision,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $editedAt,
    ) {}
}
