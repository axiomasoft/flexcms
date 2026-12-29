<?php

declare(strict_types=1);

namespace Chatom\ReadState\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MarkRead
{
    public function __construct(
        public ChannelId $channel,
        public ActorRef $reader,
        public ?MessageId $upTo = null,
        public ?SpaceId $space = null,
    ) {}
}
