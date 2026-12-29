<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Data;

use Chatom\Spaces\Exceptions\StaleScopeException;
use Packman\Attributes\Internal;

/**
 * Serializable space/actor/operation scope. Jobs and queued listeners
 * carry these scalars, then reload authoritative objects. Never holds Request,
 * Container, or live models.
 */
#[Internal]
final readonly class ScopeIdentity
{
    public function __construct(
        public string $spaceId,
        public string $actorId,
        public string $definitionDigest,
        public ?string $channelId = null,
        public ?string $objectId = null,
    ) {}

    /**
     * @return array{space: string, actor_id: string, definition_digest: string, channel_id: string|null, object_id: string|null}
     */
    public function toArray(): array
    {
        return [
            'space' => $this->spaceId,
            'actor_id' => $this->actorId,
            'definition_digest' => $this->definitionDigest,
            'channel_id' => $this->channelId,
            'object_id' => $this->objectId,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        $spaceId = $payload['space'] ?? null;
        $actorId = $payload['actor_id'] ?? null;
        $digest = $payload['definition_digest'] ?? null;

        if (! is_string($spaceId) || $spaceId === '' || ! is_string($actorId) || $actorId === '' || ! is_string($digest) || $digest === '') {
            throw StaleScopeException::forMessage('Serialized chatom scope is missing space, actor or definition digest.');
        }

        $channelId = $payload['channel_id'] ?? null;
        $objectId = $payload['object_id'] ?? null;

        return new self(
            spaceId: $spaceId,
            actorId: $actorId,
            definitionDigest: $digest,
            channelId: is_string($channelId) && $channelId !== '' ? $channelId : null,
            objectId: is_string($objectId) && $objectId !== '' ? $objectId : null,
        );
    }
}
