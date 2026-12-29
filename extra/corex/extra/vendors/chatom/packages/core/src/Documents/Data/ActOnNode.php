<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ActOnNode
{
    /** @param scalar|array<array-key, mixed>|null $value Decoded JSON action value; nested values are validated by the handler. */
    public function __construct(
        public MessageId $message,
        public string $instanceId,
        public string $actionId,
        mixed $value,
        public ActorRef $actor,
        public ?string $idempotencyKey = null,
        public ?SpaceId $space = null,
    ) {
        if ($instanceId === '') {
            throw InvalidCommandException::field(self::class, 'instanceId', 'must not be empty');
        }

        if ($actionId === '') {
            throw InvalidCommandException::field(self::class, 'actionId', 'must not be empty');
        }

        if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 128)) {
            throw InvalidCommandException::field(self::class, 'idempotencyKey', 'must be 1..128 bytes');
        }

        $this->value = ImmutableJson::copy($value);
    }

    /** @var scalar|array<array-key, mixed>|null */
    public mixed $value;
}
