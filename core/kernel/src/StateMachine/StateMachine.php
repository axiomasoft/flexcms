<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\StateMachine;

use BackedEnum;
use Closure;
use FlexCMS\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use ReflectionMethod;
use TypeError;

/**
 * Enforces single-write-path state transitions validated against TransitionGraph
 * and scoped inside StateMachineSqlGuard for explicit target tables.
 */
final readonly class StateMachine
{
    /** @var non-empty-list<string> */
    private array $allowedTables;

    private ?ConnectionInterface $connection;

    /** @var (Closure(object): string)|null */
    private ?Closure $stateReader;

    private string $gucName;

    /**
     * @param  non-empty-list<string>|ConnectionInterface|null  $allowedTablesOrConnection
     * @param  ConnectionInterface|(callable(object): string)|null  $connectionOrStateReader
     * @param  (callable(object): string)|string|null  $stateReaderOrGucName
     */
    public function __construct(
        private TransitionGraph $graph,
        private StateMachineSqlGuard $sqlGuard,
        array|ConnectionInterface|null $allowedTablesOrConnection = null,
        mixed $connectionOrStateReader = null,
        mixed $stateReaderOrGucName = null,
        string $gucName = StateMachineSqlGuard::DEFAULT_GUC_NAME,
    ) {
        if (is_array($allowedTablesOrConnection)) {
            if ($connectionOrStateReader !== null && ! $connectionOrStateReader instanceof ConnectionInterface) {
                throw new TypeError(sprintf(
                    '%s::__construct(): Argument #4 ($connection) must be of type ?%s, %s given.',
                    self::class,
                    ConnectionInterface::class,
                    get_debug_type($connectionOrStateReader),
                ));
            }
            if ($stateReaderOrGucName !== null && ! is_callable($stateReaderOrGucName)) {
                throw new TypeError(sprintf(
                    '%s::__construct(): Argument #5 ($stateReader) must be of type ?callable, %s given.',
                    self::class,
                    get_debug_type($stateReaderOrGucName),
                ));
            }

            // Validate eagerly without storing normalized keys so StateMachineSqlGuard::enter() normalizes once.
            StateMachineSqlGuard::normalizeAllowedTables($allowedTablesOrConnection);
            $this->allowedTables = $allowedTablesOrConnection;
            $this->connection = $connectionOrStateReader;
            /** @var (Closure(object): string)|null $reader */
            $reader = $stateReaderOrGucName !== null ? Closure::fromCallable($stateReaderOrGucName) : null;
            $this->stateReader = $reader;
            $this->gucName = $gucName;

            return;
        }

        if ($connectionOrStateReader !== null && ! is_callable($connectionOrStateReader)) {
            throw new TypeError(sprintf(
                '%s::__construct(): Legacy argument #4 ($stateReader) must be of type ?callable, %s given.',
                self::class,
                get_debug_type($connectionOrStateReader),
            ));
        }
        if ($stateReaderOrGucName !== null && ! is_string($stateReaderOrGucName)) {
            throw new TypeError(sprintf(
                '%s::__construct(): Legacy argument #5 ($gucName) must be of type string, %s given.',
                self::class,
                get_debug_type($stateReaderOrGucName),
            ));
        }

        // Legacy N-1 callers omit $allowedTables; use a non-wildcard sentinel that cannot authorize real SQL tables.
        $this->allowedTables = ['__n1_unscoped_entity__'];
        $this->connection = $allowedTablesOrConnection;
        /** @var (Closure(object): string)|null $legacyReader */
        $legacyReader = $connectionOrStateReader !== null ? Closure::fromCallable($connectionOrStateReader) : null;
        $this->stateReader = $legacyReader;
        $this->gucName = $stateReaderOrGucName ?? $gucName;
    }

    public function onConnection(ConnectionInterface $connection): self
    {
        return new self(
            $this->graph,
            $this->sqlGuard,
            $this->allowedTables,
            $connection,
            $this->stateReader,
            $this->gucName,
        );
    }

    /**
     * Fires a validated transition on $entity under a transaction-scoped SQL guard token.
     *
     * @template TReturn
     *
     * @param  callable(object, string, string): TReturn  $apply
     * @return TReturn
     *
     * @throws InvalidTransitionException
     */
    public function fire(object $entity, string $targetState, callable $apply): mixed
    {
        if (trim($targetState) === '') {
            throw new InvalidArgumentException('Target state must be a non-empty string.');
        }

        $currentState = $this->extractState($entity);
        if (! $this->graph->canTransition($currentState, $targetState)) {
            throw new InvalidTransitionException(
                $entity::class,
                $currentState,
                $targetState,
                $this->graph->allowedTargets($currentState),
            );
        }

        return $this->sqlGuard->runGuarded(
            $entity::class,
            $this->allowedTables,
            static fn (string $token): mixed => $apply($entity, $targetState, $token),
            $this->connection,
            $this->gucName,
        );
    }

    private function extractState(object $entity): string
    {
        if ($this->stateReader !== null) {
            $state = ($this->stateReader)($entity);
            if ($state === '') {
                throw new InvalidArgumentException('Configured stateReader must return a non-empty state string.');
            }

            return $state;
        }

        foreach (['currentState', 'status', 'state', 'getStatus', 'getState'] as $method) {
            if (! method_exists($entity, $method)) {
                continue;
            }
            $ref = new ReflectionMethod($entity, $method);
            if (! $ref->isPublic() || $ref->isStatic() || $ref->getNumberOfRequiredParameters() > 0) {
                continue;
            }
            $value = $ref->invoke($entity);
            if (($resolved = self::normalizeStateValue($value)) !== null) {
                return $resolved;
            }
        }

        // 1) Declared / dynamic public properties
        $publicProps = get_object_vars($entity);
        foreach (['status', 'state'] as $property) {
            if (array_key_exists($property, $publicProps) && ($resolved = self::normalizeStateValue($publicProps[$property])) !== null) {
                return $resolved;
            }
        }

        // 2) Magic-accessible properties (e.g. ORM models using __isset/__get)
        foreach (['status', 'state'] as $property) {
            if (isset($entity->{$property}) && ($resolved = self::normalizeStateValue($entity->{$property})) !== null) {
                return $resolved;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unable to determine current state for entity %s; provide a stateReader or expose status/state.',
            $entity::class,
        ));
    }

    private static function normalizeStateValue(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $raw = (string) $value->value;

            return $raw !== '' ? $raw : null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
