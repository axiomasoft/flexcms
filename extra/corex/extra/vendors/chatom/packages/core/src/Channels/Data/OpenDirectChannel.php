<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OpenDirectChannel
{
    public function __construct(
        public ActorRef $first,
        public ActorRef $second,
        public ?SpaceId $space = null,
    ) {}
}
