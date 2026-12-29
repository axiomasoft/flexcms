<?php

declare(strict_types=1);

namespace Chatom\Pins\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MessageUnpinned
{
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageId $message,
        public ActorRef $actor,
    ) {}
}
