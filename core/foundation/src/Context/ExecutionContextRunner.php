<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context;

use Closure;
use FlexCMS\Foundation\Context\Exceptions\StaleEpochJobException;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Context;
use RuntimeException;
use Tenant\Data\Context\Purpose;
use Tenant\Tenant;
use Throwable;

final readonly class ExecutionContextRunner
{
    public const string LARAVEL_CONTEXT_KEY = 'corex.execution_context';

    /**
     * @param  (Closure(Throwable): void)|null  $onRestoreFailure
     */
    public function __construct(
        private ContextStateHolder $holder,
        private ?ConnectionResolverInterface $connections = null,
        private ?Tenant $tenant = null,
        private ?Closure $onRestoreFailure = null,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(ExecutionContext): T  $fn
     * @return T
     */
    public function run(ExecutionContext $ctx, Purpose $purpose, Closure $fn): mixed
    {
        $previous = $this->holder->current();

        $execute = function () use ($ctx, $fn): mixed {
            $this->holder->bind($ctx);

            return $fn($ctx);
        };

        try {
            if ($this->tenant instanceof Tenant) {
                /** @var T $result */
                $result = $this->tenant->run($ctx->toSelection(), $purpose, static fn (): mixed => $execute());

                return $result;
            }

            return $execute();
        } finally {
            $this->holder->restore($previous);
            $this->forgetRecordModificationState();
            $this->verifyRestored($previous);
        }
    }

    public function resetForOctane(): void
    {
        $this->holder->reset();
        $this->forgetRecordModificationState();
        if (class_exists(Context::class)) {
            try {
                Context::forget(self::LARAVEL_CONTEXT_KEY);
            } catch (Throwable) {
                // Context facade may be unbound in isolated unit runs.
            }
        }
    }

    /**
     * @return array{
     *     installationId: string,
     *     tenantId: string,
     *     isolationMode: string,
     *     scopeType: string,
     *     scopeId: string,
     *     locale: string,
     *     channel: string,
     *     restoreEpoch: string,
     *     appId: string,
     * }
     */
    public function dehydrate(ExecutionContext $ctx): array
    {
        return $ctx->toScalarProjection();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function hydrate(array $payload, string $currentRestoreEpoch): ExecutionContext
    {
        $ctx = ExecutionContext::fromScalarProjection($payload);

        if (! hash_equals($currentRestoreEpoch, $ctx->restoreEpoch)) {
            throw new StaleEpochJobException(
                expectedEpoch: $currentRestoreEpoch,
                actualEpoch: $ctx->restoreEpoch,
            );
        }

        return $ctx;
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(ExecutionContext): T  $fn
     * @return T
     */
    public function runQueueJob(array $payload, string $currentRestoreEpoch, Purpose $purpose, Closure $fn): mixed
    {
        $ctx = $this->hydrate($payload, $currentRestoreEpoch);

        try {
            return $this->run($ctx, $purpose, $fn);
        } finally {
            $this->holder->reset();
            $this->forgetRecordModificationState();
        }
    }

    private function forgetRecordModificationState(): void
    {
        if (! $this->connections instanceof ConnectionResolverInterface) {
            return;
        }

        if ($this->connections instanceof DatabaseManager) {
            foreach ($this->connections->getConnections() as $connection) {
                $connection->forgetRecordModificationState();
            }

            return;
        }

        $connection = $this->connections->connection();
        if ($connection instanceof Connection) {
            $connection->forgetRecordModificationState();
        }
    }

    private function verifyRestored(ExecutionContext|UnboundContext $previous): void
    {
        $actual = $this->holder->current();
        $matches = ($previous instanceof UnboundContext && $actual instanceof UnboundContext)
            || ($previous instanceof ExecutionContext && $actual instanceof ExecutionContext && $previous->equals($actual));

        if (! $matches) {
            $error = new RuntimeException('execution_context_restore_failed');
            if ($this->onRestoreFailure instanceof Closure) {
                ($this->onRestoreFailure)($error);
            }

            throw $error;
        }
    }
}
