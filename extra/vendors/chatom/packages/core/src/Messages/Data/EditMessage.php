<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class EditMessage
{
    /** @param array<string, mixed>|null $extraData */
    public function __construct(
        public MessageId $message,
        public ActorRef $actor,
        public MessageDocument $content,
        public int $expectedRevision,
        public ?SpaceId $space = null,
        ?array $extraData = null,
    ) {
        if ($expectedRevision < 1) {
            throw InvalidCommandException::field(self::class, 'expectedRevision', 'must be positive');
        }

        $this->extraData = $extraData === null ? null : ImmutableJson::object($extraData);
    }

    /** @var array<string, mixed>|null */
    public ?array $extraData;
}
