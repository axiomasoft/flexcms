<?php

declare(strict_types=1);

namespace Chatom\Reactions\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class RemoveReaction
{
    public function __construct(
        public MessageId $message,
        public ActorRef $actor,
        public string $emoji,
        public ?SpaceId $space = null,
    ) {
        if ($emoji === '' || strlen($emoji) > 64) {
            throw InvalidCommandException::field(self::class, 'emoji', 'must be 1..64 bytes');
        }
    }
}
