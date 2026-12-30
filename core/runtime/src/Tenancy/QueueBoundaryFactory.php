<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Closure;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Runtime\QueueRegistry;
use FlexCMS\Runtime\RuntimeServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleInterruptCommand;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Providers\ArtisanServiceProvider;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Throwable;

final readonly class QueueBoundaryFactory
{
    /** @var list<string> */
    public const array REQUIRED_VERSION_FIELDS = [
        'binding_version',
        'placement_epoch',
        'policy_epoch',
        'staff_epoch',
    ];

    /** @var list<string> */
    public const array VERSION_FIELDS = [
        'binding_version',
        'placement_epoch',
        'policy_epoch',
        'staff_epoch',
        'venue_authority_epoch',
    ];

    /** @param Closure(): string $activeGeneration */
    public function __construct(
        private QueueRegistry $registry,
        private TenantRuntime $runtime,
        private Closure $activeGeneration,
    ) {}

    /** Keep worker control keys out of the default tenant cache. */
    public static function registerControlCommands(Application $app): void
    {
        $app->register(ArtisanServiceProvider::class);
        $central = static fn (Application $app): Repository => $app->make(CacheFactory::class)->store('central');
        $app->when(ScheduleInterruptCommand::class)->needs(Repository::class)->give($central);
        $app->afterResolving(Schedule::class, static fn (Schedule $schedule) => $schedule->useCache('central'));
        $app->singleton(RestartCommand::class, static fn (Application $app) => new RestartCommand($central($app)));
        $app->singleton(WorkCommand::class, static function (Application $app) use ($central): WorkCommand {
            $worker = $app->make('queue.worker');

            return new WorkCommand($worker, $central($app));
        });
    }

    /**
     * Build a flat, JCS/HMAC-compatible payload carrying the operation key, recovery generation,
     * and all mandatory profile versions without embedding any live session state.
     *
     * @param  array<string, mixed>  $versions
     * @param  array<string, bool|int|string|null>  $data
     * @return array<string, bool|int|string|null>
     */
    public static function envelopePayload(
        string $operationRef,
        string $recoveryGeneration,
        array $versions,
        array $data = [],
    ): array {
        if (! self::isValidOperationKey($operationRef)) {
            throw new LogicException('Operation key must be a non-empty printable string up to 128 bytes.');
        }
        if (preg_match('/\A[0-9a-f]{32}\z/', $recoveryGeneration) !== 1) {
            throw new LogicException('Recovery generation must be a 32-character lowercase hex string.');
        }
        if (array_key_exists('idempotency_key', $data) && $data['idempotency_key'] !== $operationRef) {
            throw new LogicException('Conflicting operation_ref and idempotency_key aliases.');
        }

        foreach (self::REQUIRED_VERSION_FIELDS as $field) {
            if (! array_key_exists($field, $versions) || ! is_int($versions[$field]) || $versions[$field] < 0) {
                throw new LogicException('Missing or invalid required version field: '.$field);
            }
        }

        $payload = $data;
        $payload['operation_ref'] = $operationRef;
        $payload['recovery_generation'] = $recoveryGeneration;
        foreach (self::VERSION_FIELDS as $field) {
            if (array_key_exists($field, $versions)) {
                if (! is_int($versions[$field]) || $versions[$field] < 0) {
                    throw new LogicException('Invalid version field value: '.$field);
                }
                $payload[$field] = $versions[$field];
            }
        }

        return $payload;
    }

    /**
     * The registry calls this only after the worker boundary resets connections and verifies the envelope.
     *
     * @param  Closure(array<string, bool|int|string|null>): Selection  $select
     * @param  Closure(array<string, bool|int|string|null>): mixed  $handle
     */
    public function register(string $type, Closure $select, Closure $handle): void
    {
        $this->registry->register($type, function (array $payload) use ($select, $handle): mixed {
            try {
                $selection = $select($payload);
                if (! TenantSelectionMode::isTenant($selection)) {
                    throw new ContextDenied;
                }

                return $this->runtime->run($selection, new Purpose('tenant:queue'), function () use ($payload, $handle): mixed {
                    RecoveryGenerationFence::assertMatches(($this->activeGeneration)(), $payload['recovery_generation'] ?? null);

                    return $handle($payload);
                });
            } catch (Throwable $failure) {
                $this->abortIfPoisoned();

                throw $failure;
            }
        });
    }

    /**
     * Register a queue handler that enforces mandatory independent versions at receive time,
     * rejects conflicting operation key aliases, binds outcomes to scope/type/command fingerprint,
     * atomically claims execution before invoking the handler, and records contested outcomes for
     * operator reconciliation (at most once per failure).
     *
     * @param  Closure(array<string, bool|int|string|null>): Selection  $select
     * @param  Closure(array<string, bool|int|string|null>): mixed  $handle
     * @param  Closure(string, array{type: string, scope: string, command_fingerprint: string}): array<string, mixed>  $claimOutcome
     * @param  Closure(string, array{status: string, type: string, scope: string, command_fingerprint: string, result?: mixed}): void  $finishOutcome
     * @param  Closure(array<string, bool|int|string|null>): void  $recordReconciliation
     * @param  (Closure(array<string, bool|int|string|null>): array<string, int|string|null>)|null  $currentVersions
     */
    public function registerReevaluated(
        string $type,
        Closure $select,
        Closure $handle,
        Closure $claimOutcome,
        Closure $finishOutcome,
        Closure $recordReconciliation,
        ?Closure $currentVersions = null,
    ): void {
        $this->registry->register($type, function (array $payload) use (
            $type,
            $select,
            $handle,
            $claimOutcome,
            $finishOutcome,
            $recordReconciliation,
            $currentVersions,
        ): mixed {
            $keyInfo = self::extractOperationKey($payload);
            if ($keyInfo['error'] !== null) {
                $recordReconciliation([
                    'type' => $type,
                    'operation_ref' => $keyInfo['key'],
                    'reason' => $keyInfo['error'],
                ]);
                throw new ContextDenied;
            }
            $operationKey = $keyInfo['key'];
            assert($operationKey !== null);

            $recorded = false;
            $record = static function (array $entry) use (&$recorded, $recordReconciliation): void {
                if (! $recorded) {
                    $recorded = true;
                    /** @var array<string, bool|int|string|null> $entry */
                    $recordReconciliation($entry);
                }
            };

            try {
                $selection = $select($payload);
                if (! TenantSelectionMode::isTenant($selection)) {
                    $record([
                        'type' => $type,
                        'operation_ref' => $operationKey,
                        'reason' => 'non_tenant_selection',
                    ]);
                    throw new ContextDenied;
                }

                return $this->runtime->run($selection, new Purpose('tenant:queue'), function () use (
                    $type,
                    $payload,
                    $operationKey,
                    $selection,
                    $handle,
                    $claimOutcome,
                    $finishOutcome,
                    $record,
                    $currentVersions,
                ): mixed {
                    RecoveryGenerationFence::assertMatches(($this->activeGeneration)(), $payload['recovery_generation'] ?? null);

                    // Fail closed if any mandatory expected version is missing or invalid (including legacy payloads).
                    foreach (self::REQUIRED_VERSION_FIELDS as $field) {
                        if (! array_key_exists($field, $payload) || ! is_int($payload[$field]) || $payload[$field] < 0) {
                            $record([
                                'type' => $type,
                                'operation_ref' => $operationKey,
                                'reason' => 'missing_required_version',
                                'field' => $field,
                            ]);
                            throw new ContextDenied;
                        }
                    }

                    // Fail closed if authoritative current-version provider is absent or fails.
                    if ($currentVersions === null) {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'current_versions_provider_missing',
                        ]);
                        throw new ContextDenied;
                    }

                    try {
                        $actual = $currentVersions($payload);
                    } catch (Throwable $providerFailure) {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'current_versions_unavailable',
                            'exception_class' => $providerFailure::class,
                        ]);
                        throw $providerFailure;
                    }

                    foreach (self::REQUIRED_VERSION_FIELDS as $field) {
                        if (! array_key_exists($field, $actual) || ! is_int($actual[$field]) || $actual[$field] < 0) {
                            $record([
                                'type' => $type,
                                'operation_ref' => $operationKey,
                                'reason' => 'missing_current_version',
                                'field' => $field,
                            ]);
                            throw new ContextDenied;
                        }
                    }

                    foreach (self::VERSION_FIELDS as $field) {
                        $hasReq = array_key_exists($field, $payload);
                        $hasAct = array_key_exists($field, $actual);
                        if (! $hasReq && ! $hasAct) {
                            continue;
                        }
                        if (! $hasReq || ! $hasAct || ! is_int($payload[$field]) || ! is_int($actual[$field])) {
                            $record([
                                'type' => $type,
                                'operation_ref' => $operationKey,
                                'reason' => 'missing_required_version',
                                'field' => $field,
                            ]);
                            throw new ContextDenied;
                        }
                        if ($actual[$field] !== $payload[$field]) {
                            $record([
                                'type' => $type,
                                'operation_ref' => $operationKey,
                                'reason' => 'version_mismatch',
                                'mismatched_field' => $field,
                                'expected' => $payload[$field],
                                'actual' => $actual[$field],
                            ]);
                            throw new ContextDenied;
                        }
                    }

                    $identity = self::operationIdentity($type, $selection, $operationKey, $payload);

                    try {
                        $claim = $claimOutcome($operationKey, $identity);
                    } catch (Throwable $storeFailure) {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'outcome_store_unavailable',
                            'exception_class' => $storeFailure::class,
                        ]);
                        throw $storeFailure;
                    }

                    $status = $claim['status'] ?? null;
                    if (! is_string($status)) {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'outcome_store_invalid_state',
                        ]);
                        throw new LogicException('Invalid outcome claim status for operation: '.$operationKey);
                    }

                    if ($status === 'committed') {
                        if (! self::outcomeMatchesIdentity($claim, $identity)) {
                            $record([
                                'type' => $type,
                                'operation_ref' => $operationKey,
                                'reason' => 'operation_identity_conflict',
                            ]);
                            throw new ContextDenied;
                        }

                        return $claim['result'] ?? null;
                    }

                    if ($status !== 'claimed') {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'outcome_reconciliation_required',
                            'prior_status' => $status,
                        ]);
                        throw new LogicException('Outcome reconciliation required for operation: '.$operationKey);
                    }

                    try {
                        $result = $handle($payload);
                    } catch (Throwable $handlerFailure) {
                        try {
                            $finishOutcome($operationKey, [
                                'status' => 'uncertain',
                                'type' => $identity['type'],
                                'scope' => $identity['scope'],
                                'command_fingerprint' => $identity['command_fingerprint'],
                            ]);
                        } catch (Throwable) {
                            // Keep original handler failure; reservation remains non-committed.
                        }
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'handler_failed_uncertain',
                            'exception_class' => $handlerFailure::class,
                        ]);
                        throw $handlerFailure;
                    }

                    try {
                        $finishOutcome($operationKey, [
                            'status' => 'committed',
                            'type' => $identity['type'],
                            'scope' => $identity['scope'],
                            'command_fingerprint' => $identity['command_fingerprint'],
                            'result' => $result,
                        ]);
                    } catch (Throwable $commitFailure) {
                        $record([
                            'type' => $type,
                            'operation_ref' => $operationKey,
                            'reason' => 'outcome_commit_failed',
                            'exception_class' => $commitFailure::class,
                        ]);
                        throw $commitFailure;
                    }

                    return $result;
                });
            } catch (Throwable $failure) {
                $record(self::classifyFailure($type, $operationKey, $failure));
                $this->abortIfPoisoned();
                throw $failure;
            }
        });
    }

    /**
     * Compatible rollback adapter for the same queue job type and signed envelope:
     * reuses the legacy register() path while preserving the original operation key,
     * reading any already-committed receipt (verified against scope/type/command fingerprint),
     * and refusing duplicate writes on already-accepted or uncertain operations.
     *
     * @param  Closure(array<string, bool|int|string|null>): Selection  $select
     * @param  Closure(array<string, bool|int|string|null>): mixed  $handle
     * @param  Closure(string): ?array{status: string, type?: string, scope?: string, command_fingerprint?: string, result?: mixed}  $lookupOutcome
     * @param  Closure(array<string, bool|int|string|null>): void  $recordReconciliation
     */
    public function registerCompatibleRollback(
        string $type,
        Closure $select,
        Closure $handle,
        Closure $lookupOutcome,
        Closure $recordReconciliation,
    ): void {
        $box = new class
        {
            public ?Selection $selection = null;
        };
        $this->register(
            $type,
            static function (array $payload) use ($select, $box): Selection {
                $box->selection = $select($payload);

                return $box->selection;
            },
            static function (array $payload) use (
                $type,
                $handle,
                $lookupOutcome,
                $recordReconciliation,
                $box,
            ): mixed {
                $keyInfo = self::extractOperationKey($payload);
                if ($keyInfo['error'] !== null) {
                    $recordReconciliation([
                        'type' => $type,
                        'operation_ref' => $keyInfo['key'],
                        'reason' => $keyInfo['error'],
                    ]);
                    throw new ContextDenied;
                }
                $operationKey = $keyInfo['key'];
                assert($operationKey !== null);
                $selection = $box->selection;
                if (! $selection instanceof Selection) {
                    throw new ContextDenied;
                }

                $identity = self::operationIdentity($type, $selection, $operationKey, $payload);
                $existing = $lookupOutcome($operationKey);
                if ($existing !== null) {
                    if ($existing['status'] === 'committed') {
                        if (! self::outcomeMatchesIdentity($existing, $identity)) {
                            $recordReconciliation([
                                'type' => $type,
                                'operation_ref' => $operationKey,
                                'reason' => 'operation_identity_conflict',
                            ]);
                            throw new ContextDenied;
                        }

                        return $existing['result'] ?? null;
                    }
                    $recordReconciliation([
                        'type' => $type,
                        'operation_ref' => $operationKey,
                        'reason' => 'outcome_reconciliation_required',
                        'prior_status' => $existing['status'],
                    ]);
                    throw new LogicException('Outcome reconciliation required for operation: '.$operationKey);
                }

                return $handle($payload);
            },
        );
    }

    /**
     * @param  array<string, bool|int|string|null>  $payload
     * @return array{type: string, scope: string, command_fingerprint: string}
     */
    public static function operationIdentity(
        string $type,
        Selection $selection,
        string $operationKey,
        array $payload,
    ): array {
        $identity = $selection->identity;
        $binding = $selection->expectedBinding;
        if ($identity === null || $binding === null) {
            throw new ContextDenied;
        }
        $scope = implode(':', [
            $selection->mode->value,
            $identity->namespace,
            $identity->id,
            $binding->resourceRef,
            $binding->incarnation,
        ]);

        $command = $payload;
        unset($command['operation_ref'], $command['idempotency_key']);
        ksort($command);

        $canonical = (new JcsCanonicalizer)->canonicalize(
            json_encode([
                'type' => $type,
                'scope' => $scope,
                'operation_key' => $operationKey,
                'command' => (object) $command,
            ], JSON_THROW_ON_ERROR),
            zeroFloat: true,
        );

        return [
            'type' => $type,
            'scope' => $scope,
            'command_fingerprint' => hash('sha256', $canonical),
        ];
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @param  array{type: string, scope: string, command_fingerprint: string}  $identity
     */
    private static function outcomeMatchesIdentity(array $outcome, array $identity): bool
    {
        $storedType = $outcome['type'] ?? null;
        $storedScope = $outcome['scope'] ?? null;
        $storedFp = $outcome['command_fingerprint'] ?? null;

        return is_string($storedType) && hash_equals($identity['type'], $storedType)
            && is_string($storedScope) && hash_equals($identity['scope'], $storedScope)
            && is_string($storedFp) && hash_equals($identity['command_fingerprint'], $storedFp);
    }

    /**
     * @param  array<string, bool|int|string|null>  $payload
     * @return array{key: ?string, error: ?string}
     */
    private static function extractOperationKey(array $payload): array
    {
        $hasOp = array_key_exists('operation_ref', $payload);
        $hasIdem = array_key_exists('idempotency_key', $payload);

        if ($hasOp && $hasIdem) {
            $op = $payload['operation_ref'];
            $idem = $payload['idempotency_key'];
            if (! is_string($op) || ! self::isValidOperationKey($op)
                || ! is_string($idem) || ! self::isValidOperationKey($idem)
                || ! hash_equals($op, $idem)) {
                return [
                    'key' => is_string($op) && self::isValidOperationKey($op) ? $op : null,
                    'error' => 'conflicting_operation_key_aliases',
                ];
            }

            return ['key' => $op, 'error' => null];
        }

        $candidate = $hasOp ? $payload['operation_ref'] : ($hasIdem ? $payload['idempotency_key'] : null);
        if (! is_string($candidate) || ! self::isValidOperationKey($candidate)) {
            return ['key' => null, 'error' => 'missing_operation_key'];
        }

        return ['key' => $candidate, 'error' => null];
    }

    /** @return array<string, bool|int|string|null> */
    private static function classifyFailure(string $type, string $operationKey, Throwable $failure): array
    {
        $reason = match (true) {
            $failure instanceof RecoveryGenerationFence => 'fenced_recovery_generation',
            $failure instanceof StaleRoute => 'stale_route',
            $failure instanceof StaleIncarnation => 'stale_incarnation',
            $failure instanceof BindingMismatch => 'binding_mismatch',
            $failure instanceof ContextUnavailable => 'context_unavailable',
            $failure instanceof ContextDenied => 'access_revoked',
            $failure instanceof TenantFailure => 'tenant_failure',
            default => 'unexpected_failure',
        };

        $entry = [
            'type' => $type,
            'operation_ref' => $operationKey,
            'reason' => $reason,
        ];
        if ($reason === 'tenant_failure' || $reason === 'unexpected_failure') {
            $entry['exception_class'] = $failure::class;
        }

        return $entry;
    }

    private static function isValidOperationKey(string $value): bool
    {
        return $value !== '' && strlen($value) <= 128 && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;
    }

    private function abortIfPoisoned(): void
    {
        try {
            $this->runtime->current();
        } catch (RuntimePoisoned $poison) {
            RuntimeServiceProvider::abortPoisoned(
                new RuntimePoisonedException('Tenant worker failed to restore its frame.', ConnectionHygiene::POISON_EXIT, $poison),
            );
        }
    }
}
