<?php

declare(strict_types=1);

namespace Chatom\Pins\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class PinView
{
    public function __construct(
        public string $id,
        public ChannelId $channel,
        public MessageId $message,
        public ActorRef $pinnedBy,
        public DateTimeImmutable $pinnedAt,
        public ?MessageView $messageView = null,
    ) {}
}
