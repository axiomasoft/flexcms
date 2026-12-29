<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class DeleteMessage
{
    public function __construct(
        public MessageId $message,
        public ActorRef $actor,
        public DeleteScope $scope,
        public int $expectedRevision,
        public ?SpaceId $space = null,
    ) {
        if ($expectedRevision < 1) {
            throw InvalidCommandException::field(self::class, 'expectedRevision', 'must be positive');
        }
    }
}
