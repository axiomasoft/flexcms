<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Data\OperationResult;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use WeakMap;

/**
 * Runs plugin operations through the shared OperationRunner. Core operations keep their domain APIs (their
 * commands are internal), so only operations declared by an enabled plugin are accepted here.
 */
#[Internal]
final readonly class PipelineOperations implements Operations
{
    public function __construct(
        private RuntimeDefinitions $definitions,
        private OperationRunner $runner,
        private OperationStarts $starts,
        private SpaceRegistry $spaces,
    ) {}

    public function run(string $operation, SpaceId $space, ActorRef $actor, object $command): OperationResult
    {
        $definition = $this->operationById($operation);

        if (! $definition instanceof OperationDefinition) {
            throw new InvalidArgumentException("[{$operation}] is not an operation of an enabled plugin.");
        }

        if ($definition->command !== null && ! $command instanceof $definition->command) {
            throw new InvalidArgumentException("[{$operation}] expects a {$definition->command} command, got ".$command::class.'.');
        }

        $running = $this->runner->run($this->starts->for($operation, $this->spaces->get($space->value), $actor, $command));
        $verdict = $running->has(ReceiptVerdict::class) ? $running->get(ReceiptVerdict::class) : null;

        return new OperationResult(
            operation: $operation,
            operationId: $running->operationId(),
            outcome: match (true) {
                $verdict instanceof ReceiptVerdict && ! $verdict->ranNow => ReceiptCode::Replayed,
                $running->changed() => ReceiptCode::Created,
                default => ReceiptCode::Unchanged,
            },
            facts: $running->facts(),
        );
    }

    private function operationById(string $operation): ?OperationDefinition
    {
        /** @var WeakMap<RuntimeDefinitions, array<string, OperationDefinition>>|null $index */
        static $index = null;
        $index ??= new WeakMap;

        if (! isset($index[$this->definitions])) {
            $map = [];
            foreach ($this->definitions->plugins->operations as $candidate) {
                $map[$candidate->id] = $candidate;
            }
            $index[$this->definitions] = $map;
        }

        /** @var array<string, OperationDefinition> $byId */
        $byId = $index[$this->definitions];

        return $byId[$operation] ?? null;
    }
}
