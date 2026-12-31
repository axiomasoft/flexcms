<?php

declare(strict_types=1);

namespace Flex\Runtime\Operations;

use Closure;
use Flex\Kernel\Scope\ScopeContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Product-neutral extension points of the 3-phase OperationPipeline (S17).
 *
 * The host cell (via its SDK bridge) supplies every policy decision as a closure; the pipeline
 * only owns ordering, transaction placement and channel projection. All hooks are immutable,
 * so one instance is safely shared by every request served by a long-lived worker.
 */
final readonly class PipelineHooks
{
    /** @var Closure(): int */
    private Closure $monotonicClockNsFn;

    /** @var Closure(ScopeContext, OperationRequestEnvelope, CompiledOperationSpec): ScopeContext */
    private Closure $contextFactoryFn;

    /**
     * @param  Closure(array<array-key, mixed>, array<string, mixed>): void  $schemaValidatorFn
     * @param  Closure(OperationRequestEnvelope, CompiledOperationSpec): ScopeContext  $scopeResolverFn
     * @param  Closure(ScopeContext, CompiledOperationSpec): void  $tariffGateFn  Wraps the host tariff decision port
     *                                                                            (incl. `requiresUserSeat` / `seatOrdinal`).
     * @param  Closure(ScopeContext, CompiledOperationSpec, array<array-key, mixed>): void  $permissionGateFn
     * @param  Closure(ScopeContext, CompiledOperationSpec, array<array-key, mixed>): void  $flsWriteGuardFn
     * @param  Closure(ScopeContext, CompiledOperationSpec, array<array-key, mixed>, ?string): void  $confirmationGateFn
     * @param  Closure(ScopeContext, CompiledOperationSpec): void  $rateLimiterFn
     * @param  Closure(ConnectionInterface, ScopeContext): void  $epochFenceVerifierFn
     * @param  Closure(ConnectionInterface, ScopeContext, CompiledOperationSpec, string, string): ?OperationResultEnvelope  $idempotencyFenceFn
     *                                                                                                                                           Must take `pg_try_advisory_xact_lock` (never a session lock, S09); throws
     *                                                                                                                                           OperationPipeline::commandInProgress() on contention and OperationPipeline::idempotencyPayloadMismatch()
     *                                                                                                                                           on a digest mismatch; returns the stored receipt when the key was already committed.
     * @param  Closure(ConnectionInterface, ScopeContext, CompiledOperationSpec, string, string, OperationResultEnvelope): void  $idempotencyStoreFn
     * @param  Closure(string, array<array-key, mixed>): object  $inputHydratorFn
     * @param  Closure(string): object  $handlerResolverFn
     * @param  Closure(ScopeContext, CompiledOperationSpec, array<array-key, mixed>): array<array-key, mixed>  $flsReadProjectorFn
     * @param  Closure(ScopeContext, CompiledOperationSpec): void  $dirtySetSignalerFn
     * @param  (Closure(): int)|null  $monotonicClockNsFn  Defaults to `hrtime(true)`.
     * @param  (Closure(ScopeContext, OperationRequestEnvelope, CompiledOperationSpec): ScopeContext)|null  $contextFactoryFn
     *                                                                                                                         Builds the scenario execution context passed as the 2nd argument of `execute()`; defaults to the ScopeContext.
     */
    public function __construct(
        private Closure $schemaValidatorFn,
        private Closure $scopeResolverFn,
        private Closure $tariffGateFn,
        private Closure $permissionGateFn,
        private Closure $flsWriteGuardFn,
        private Closure $confirmationGateFn,
        private Closure $rateLimiterFn,
        private Closure $epochFenceVerifierFn,
        private Closure $idempotencyFenceFn,
        private Closure $idempotencyStoreFn,
        private Closure $inputHydratorFn,
        private Closure $handlerResolverFn,
        private Closure $flsReadProjectorFn,
        private Closure $dirtySetSignalerFn,
        ?Closure $monotonicClockNsFn = null,
        ?Closure $contextFactoryFn = null,
    ) {
        $this->monotonicClockNsFn = $monotonicClockNsFn ?? static fn (): int => (int) hrtime(true);
        $this->contextFactoryFn = $contextFactoryFn
            ?? static fn (ScopeContext $scope, OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): ScopeContext => $scope;
    }

    /**
     * @param  array<array-key, mixed>  $decoded
     * @param  array<string, mixed>  $schema
     */
    public function schemaValidator(array $decoded, array $schema): void
    {
        ($this->schemaValidatorFn)($decoded, $schema);
    }

    #[\NoDiscard]
    public function scopeResolver(OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): ScopeContext
    {
        return ($this->scopeResolverFn)($envelope, $spec);
    }

    public function tariffGate(ScopeContext $scope, CompiledOperationSpec $spec): void
    {
        ($this->tariffGateFn)($scope, $spec);
    }

    /** @param array<array-key, mixed> $decoded */
    public function permissionGate(ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void
    {
        ($this->permissionGateFn)($scope, $spec, $decoded);
    }

    /** @param array<array-key, mixed> $decoded */
    public function flsWriteGuard(ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void
    {
        ($this->flsWriteGuardFn)($scope, $spec, $decoded);
    }

    /** @param array<array-key, mixed> $decoded */
    public function confirmationGate(ScopeContext $scope, CompiledOperationSpec $spec, array $decoded, ?string $approvalTicket): void
    {
        ($this->confirmationGateFn)($scope, $spec, $decoded, $approvalTicket);
    }

    public function rateLimiter(ScopeContext $scope, CompiledOperationSpec $spec): void
    {
        ($this->rateLimiterFn)($scope, $spec);
    }

    public function epochFenceVerifier(ConnectionInterface $db, ScopeContext $scope): void
    {
        ($this->epochFenceVerifierFn)($db, $scope);
    }

    #[\NoDiscard]
    public function idempotencyFence(
        ConnectionInterface $db,
        ScopeContext $scope,
        CompiledOperationSpec $spec,
        string $idempotencyKey,
        string $jcsDigest,
    ): ?OperationResultEnvelope {
        return ($this->idempotencyFenceFn)($db, $scope, $spec, $idempotencyKey, $jcsDigest);
    }

    public function idempotencyStore(
        ConnectionInterface $db,
        ScopeContext $scope,
        CompiledOperationSpec $spec,
        string $idempotencyKey,
        string $jcsDigest,
        OperationResultEnvelope $result,
    ): void {
        ($this->idempotencyStoreFn)($db, $scope, $spec, $idempotencyKey, $jcsDigest, $result);
    }

    /** @param array<array-key, mixed> $mergedInput */
    #[\NoDiscard]
    public function inputHydrator(string $inputClass, array $mergedInput): object
    {
        return ($this->inputHydratorFn)($inputClass, $mergedInput);
    }

    #[\NoDiscard]
    public function handlerResolver(string $handlerClass): object
    {
        return ($this->handlerResolverFn)($handlerClass);
    }

    /**
     * @param  array<array-key, mixed>  $rawOutput
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function flsReadProjector(ScopeContext $scope, CompiledOperationSpec $spec, array $rawOutput): array
    {
        return ($this->flsReadProjectorFn)($scope, $spec, $rawOutput);
    }

    public function dirtySetSignaler(ScopeContext $scope, CompiledOperationSpec $spec): void
    {
        ($this->dirtySetSignalerFn)($scope, $spec);
    }

    #[\NoDiscard]
    public function monotonicClockNs(): int
    {
        return ($this->monotonicClockNsFn)();
    }

    #[\NoDiscard]
    public function contextFactory(ScopeContext $scope, OperationRequestEnvelope $envelope, CompiledOperationSpec $spec): ScopeContext
    {
        return ($this->contextFactoryFn)($scope, $envelope, $spec);
    }
}
