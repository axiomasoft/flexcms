<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

/**
 * Everything the runner needs to start one operation; built by the calling service.
 */
#[Internal]
final readonly class OperationStart
{
    /**
     * @param  object  $command  an OperationCommand for core operations; the plugin command for plugin operations
     * @param  list<string>  $capabilities  capabilities enabled for writes in the space
     * @param  list<object>  $facts  initial pre-transaction facts seeded onto the blackboard
     */
    public function __construct(
        public string $operation,
        public string $operationId,
        public SpaceId $space,
        public string $connection,
        public ActorRef $actor,
        public ActorKind $origin,
        public object $command,
        public ?string $channelType = null,
        public array $capabilities = [],
        public ?ActorDirectory $actors = null,
        public array $facts = [],
    ) {}
}
