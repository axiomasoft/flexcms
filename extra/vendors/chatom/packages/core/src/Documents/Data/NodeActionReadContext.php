<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageSnapshot;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeActionReadContext
{
    public function __construct(
        public NodeStateKey $key, public ActorRef $actor, public MessageSnapshot $message,
        public NodeStateSnapshot $state, public string $actionId, public MessageReadLockScope $locks,
    ) {
        if ($key->message->value !== $message->id->value || $state->reference->message->value !== $key->message->value
            || $state->reference->nodeSlug !== $key->nodeSlug || $state->reference->instanceId !== $key->instanceId
            || $actionId === '') {
            throw new InvalidArgumentException('Node action identities must agree.');
        }

    }
}
