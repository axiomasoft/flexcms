<?php

declare(strict_types=1);

namespace Chatom\Reactions\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ReactionSummary
{
    public function __construct(
        public MessageId $message,
        public ?ActorRef $viewer = null,
        public ?SpaceId $space = null,
    ) {}
}
