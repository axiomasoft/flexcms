<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Data\OperationResult;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Runs a forum operation in the forum's own space on behalf of the acting Actor — the single entry the forum
 * controllers use for every write.
 */
#[Internal]
final readonly class ForumOperations
{
    public function __construct(
        private Operations $operations,
        private ActorDirectory $actors,
        private ForumCompanionContext $context,
    ) {}

    public function run(string $operation, Actor $actor, object $command): OperationResult
    {
        return $this->operations->run(
            $operation,
            SpaceId::from($this->context->space()->getId()),
            $this->actors->refOf($actor),
            $command,
        );
    }

    /**
     * Run the operation and hand back the fact its Persist stage left on the blackboard — the row or projection the
     * HTTP response is built from.
     *
     * @template T of object
     *
     * @param  class-string<T>  $fact
     * @return T
     */
    public function runFor(string $fact, string $operation, Actor $actor, object $command): object
    {
        return $this->run($operation, $actor, $command)->fact($fact)
            ?? throw new LogicException("Forum operation [{$operation}] left no [{$fact}] fact.");
    }
}
