<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class QueryChannels
{
    public function __construct(
        public ActorRef $viewer,
        public ?SpaceId $space = null,
        public ?string $type = null,
        public bool $includeArchived = false,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {
        if ($limit < 1 || $limit > 100) {
            throw InvalidCommandException::field(self::class, 'limit', 'must be between 1 and 100');
        }
    }
}
