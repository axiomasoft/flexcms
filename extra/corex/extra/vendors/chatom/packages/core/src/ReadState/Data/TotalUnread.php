<?php

declare(strict_types=1);

namespace Chatom\ReadState\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class TotalUnread
{
    public function __construct(public ActorRef $actor, public ?SpaceId $space = null) {}
}
