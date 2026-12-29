<?php

declare(strict_types=1);

namespace Chatom\Realtime\Events;

use Chatom\Actors\Data\ActorRef;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class PresenceChanged
{
    public function __construct(
        public ActorRef $actor,
        public bool $online,
    ) {}
}
