<?php

declare(strict_types=1);

namespace Chatom\Realtime\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class TypingStopped
{
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public ActorRef $actor,
    ) {}
}
