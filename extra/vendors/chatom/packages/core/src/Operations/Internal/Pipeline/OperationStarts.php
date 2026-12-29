<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Spaces\Space;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

#[Internal]
final readonly class OperationStarts
{
    public function __construct(private ActorDirectory $actors, private CapabilityRegistry $capabilities) {}

    /**
     * @param  object  $command  an OperationCommand for core operations; the plugin command for plugin operations
     * @param  list<object>  $facts
     */
    public function for(string $operation, Space $space, Actor|ActorRef $actor, object $command, ?string $channelType = null, array $facts = []): OperationStart
    {
        $ref = $actor instanceof ActorRef ? $actor : $this->actors->refOf($actor);
        $state = $this->capabilities->forSpace($space->getId());

        return new OperationStart(
            operation: $operation,
            operationId: (string) Str::uuid7(),
            space: $space->spaceId(),
            connection: $space->connectionName(),
            actor: $ref,
            origin: $this->actors->kindOf($ref),
            command: $command,
            channelType: $channelType,
            capabilities: array_keys(array_filter(
                $state->all(),
                static fn (CapabilityState $capability): bool => $capability->allowsWrite(),
            )),
            actors: $this->actors,
            facts: $facts,
        );
    }
}
