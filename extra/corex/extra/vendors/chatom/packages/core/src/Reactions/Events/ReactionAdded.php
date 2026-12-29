<?php

declare(strict_types=1);

namespace Chatom\Reactions\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ReactionAdded
{
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageId $message,
        public ActorRef $actor,
        public string $emoji,
        public string $reactionId,
    ) {}
}
