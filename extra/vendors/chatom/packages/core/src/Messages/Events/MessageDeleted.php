<?php

declare(strict_types=1);

namespace Chatom\Messages\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MessageDeleted
{
    public function __construct(
        public SpaceId $space,
        public MessageView $message,
        public ActorRef $actor,
        public DeleteScope $scope,
    ) {}
}
