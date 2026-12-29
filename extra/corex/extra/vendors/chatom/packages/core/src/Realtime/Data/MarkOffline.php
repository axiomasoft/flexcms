<?php

declare(strict_types=1);

namespace Chatom\Realtime\Data;

use Chatom\Actors\Data\ActorRef;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MarkOffline
{
    public function __construct(public ActorRef $actor) {}
}
