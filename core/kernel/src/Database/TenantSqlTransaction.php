<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use FlexCMS\Kernel\Scope\ScopeContext;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PDO;
use Throwable;
use WeakMap;

/**
 * Single-roundtrip tenant SQL transaction runner enforcing:
 * 1) Strict SET TRANSACTION ISOLATION LEVEL statement ordering before any SELECT/set_config.
 * 2) Atomic 1-RTT CTE verifying singleton binding and setting search_path + all 7 scoped GUCs + extensions.
 * 3) PG savepoint reuse for identical nested ScopeContext and fail-closed switch rejection.
 * 4) Persistent WeakMap<PDO, TransportHealth> poison tracking across transactions until explicit clearPoison().
 * 5) 0-extra-RTT happy-path integrity checks (PDO identity, depth, inTransaction) + cross-TX silent reconnect detection.
 */
final class TenantSqlTransaction
{
    /**
     * Transport health persists across transactions on the same PDO handle until
     * explicit ConnectionHygiene::resetAll() / clearPoison($pdo) succeeds.
     *
     * @var WeakMap<PDO, array{knownBackendPid: ?int, poisoned: bool}>|null
     */
    private static ?WeakMap $transportHealth = null;

    /**
     * Active transaction stack frames keyed by ConnectionInterface.
     *
     * @var WeakMap<ConnectionInterface, array{
     *     context: ScopeContext,
     *     isolation: ?IsolationLevel,
     *     readOnly: bool,
     *     pdo: ?PDO,
     *     pdoId: ?int,
     *     backendPid: int,
     *     depth: int,
     *     poisoned: bool,
     * }>|null
     */
    private static ?WeakMap $frames = null;

    public static function isPoisoned(PDO $pdo): bool
    {
        return (self::transportHealth()[$pdo]['poisoned'] ?? false) === true;
    }

    public static function markPoisoned(PDO $pdo): void
    {
        $health = self::transportHealth();
        $entry = $health[$pdo] ?? ['knownBackendPid' => null, 'poisoned' => false];
        $entry['poisoned'] = true;
        $health[$pdo] = $entry;
    }

    /**
     * Called strictly by ConnectionHygiene::resetAll() after DISCARD ALL succeeds.
     */
    public static function clearPoison(PDO $pdo): void
    {
        $health = self::transportHealth();
        if (isset($health[$pdo])) {
            $health[$pdo] = ['knownBackendPid' => null, 'poisoned' => false];
        }
    }

    /**
     * Unified transaction entrypoint supporting both standard 1-RTT ScopeContext CTE
     * and custom host initializers.
     *
     * @template TReturn
     *
     * @param  callable(ConnectionInterface, ScopeContext): TReturn  $fn
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     * @param  (callable(PDO): array{context: ScopeContext, backendPid: int})|null  $customInitializer
     * @return TReturn
     */
    public static function run(
        ConnectionInterface $db,
        ?ScopeContext $ctx,
        callable $fn,
        ?IsolationLevel $isolation = null,
        bool $readOnly = false,
        ?callable $backendPidProbe = null,
        bool $strictPidProbeOnCommit = false,
        ?callable $customInitializer = null,
        bool $strictBackendAffinity = false,
    ): mixed {
        $frames = self::frames();
        $initialPdo = self::extractPdo($db);
        if ($initialPdo !== null && self::isPoisoned($initialPdo)) {
            throw new TenantConnectionLostException(
                'Cannot reuse a poisoned PDO handle; reset via ConnectionHygiene or disconnect first.'
            );
        }

        // --- Nested savepoint branch ---
        if (TransactionState::isOpen($db) || isset($frames[$db])) {
            $activeFrame = $frames[$db] ?? null;
            if ($activeFrame === null) {
                throw new TenantContextSwitchException(
                    'Cannot enter TenantSqlTransaction inside an unmanaged open database transaction.'
                );
            }

            if ($activeFrame['poisoned'] || ($activeFrame['pdo'] !== null && self::isPoisoned($activeFrame['pdo']))) {
                throw new TenantConnectionLostException(
                    'Cannot reuse a TenantSqlTransaction connection whose underlying transport drifted.'
                );
            }

            if ($ctx === null) {
                if ($customInitializer !== null) {
                    throw new TenantContextSwitchException(
                        'Cannot enter a nested TenantSqlTransaction with a customInitializer and null ScopeContext.'
                    );
                }

                throw new InvalidArgumentException('ScopeContext is required when no customInitializer is supplied.');
            }

            if (! $activeFrame['context']->matchesTransactionIdentity($ctx)) {
                throw new TenantContextSwitchException(
                    'Cannot switch tenant, scope, or active role inside an open TenantSqlTransaction.'
                );
            }

            if ($isolation !== null && $isolation !== $activeFrame['isolation']) {
                throw new TenantContextSwitchException(
                    'Cannot change transaction isolation level inside a nested TenantSqlTransaction.'
                );
            }

            if ($readOnly !== $activeFrame['readOnly']) {
                throw new TenantContextSwitchException(
                    'Cannot change the read-only mode inside a nested TenantSqlTransaction.'
                );
            }

            $queryBackendPid = $strictPidProbeOnCommit || $backendPidProbe !== null;
            self::assertConnectionIntact($db, $backendPidProbe, queryBackendPid: $queryBackendPid);

            $db->beginTransaction();
            $activeFrame['depth']++;
            $frames[$db] = $activeFrame;

            try {
                $result = $fn($db, $activeFrame['context']);
                self::assertConnectionIntact($db, $backendPidProbe, queryBackendPid: $queryBackendPid);
                $db->commit();

                return $result;
            } catch (Throwable $e) {
                if ($e instanceof TenantConnectionLostException) {
                    self::poisonFrameAndHandles($db, $activeFrame['pdo'], self::extractPdo($db));
                }
                self::safeRollBack($db, $activeFrame['depth'] - 1, $activeFrame['pdo']);
                throw $e;
            } finally {
                if (isset($frames[$db])) {
                    $current = $frames[$db];
                    $current['depth'] = max(1, $current['depth'] - 1);
                    $frames[$db] = $current;
                }
            }
        }

        // --- Root transaction branch ---
        $db->beginTransaction();
        $boundPdo = self::extractPdo($db);
        $initialPdoId = $boundPdo !== null ? spl_object_id($boundPdo) : null;

        try {
            if ($boundPdo !== null && self::isPoisoned($boundPdo)) {
                throw new TenantConnectionLostException(
                    'Cannot reuse a poisoned PDO handle; reset via ConnectionHygiene or disconnect first.'
                );
            }

            $effectiveIsolation = $isolation ?? ($readOnly ? IsolationLevel::RepeatableRead : null);
            // CRITICAL FM-09 ORDER: SET TRANSACTION ISOLATION LEVEL must execute strictly first after BEGIN.
            if ($effectiveIsolation !== null) {
                $db->statement($effectiveIsolation->statement($readOnly));
            }

            if ($customInitializer !== null) {
                if ($boundPdo === null) {
                    throw new TenantConnectionLostException('Custom initializer requires an active PDO instance.');
                }
                ['context' => $resolvedCtx, 'backendPid' => $backendPid] = $customInitializer($boundPdo);
            } else {
                if ($ctx === null) {
                    throw new InvalidArgumentException('ScopeContext is required when no customInitializer is supplied.');
                }
                ['sql' => $cteSql, 'bindings' => $bindings] = self::buildContextCte($ctx);
                $row = $db->selectOne($cteSql, $bindings, false);

                if (! self::isBindingOk($row)) {
                    throw new TenantBindingMismatchException(sprintf(
                        'Tenant binding verification failed for account "%s" and incarnation "%s".',
                        $ctx->accountId,
                        $ctx->incarnation,
                    ));
                }

                $backendPid = self::extractBackendPid($row) ?? 0;
                $resolvedCtx = $ctx;
            }

            $currentPdo = self::extractPdo($db);
            $currentPdoId = $currentPdo !== null ? spl_object_id($currentPdo) : null;
            if ($initialPdoId !== null && ($currentPdo !== $boundPdo || $currentPdoId !== $initialPdoId)) {
                self::poisonHandles($boundPdo, $currentPdo);
                throw new TenantConnectionLostException(
                    'Database PDO instance drifted during TenantSqlTransaction initialization.'
                );
            }

            if ($backendPid < 1) {
                self::poisonHandles($currentPdo);
                throw new TenantConnectionLostException(
                    'Could not identify the PostgreSQL backend during transaction initialization.'
                );
            }

            // Cross-TX silent reconnect detection at 0 extra RTT via WeakMap<PDO, TransportHealth>.
            // Disabled by default ($strictBackendAffinity = false) so PgBouncer transaction pooling
            // (classic/pooled profiles) can assign a different backend PID across separate transactions.
            if ($currentPdo !== null) {
                $health = self::transportHealth();
                $prevPid = $health[$currentPdo]['knownBackendPid'] ?? null;
                if ($strictBackendAffinity && $prevPid !== null && $prevPid !== $backendPid) {
                    self::markPoisoned($currentPdo);
                    throw new TenantConnectionLostException(sprintf(
                        'Silent PostgreSQL backend PID change on reused PDO (previous %d, current %d).',
                        $prevPid,
                        $backendPid,
                    ));
                }
                $health[$currentPdo] = ['knownBackendPid' => $backendPid, 'poisoned' => false];
            }

            $frames[$db] = [
                'context' => $resolvedCtx,
                'isolation' => $effectiveIsolation,
                'readOnly' => $readOnly,
                'pdo' => $currentPdo,
                'pdoId' => $currentPdoId,
                'backendPid' => $backendPid,
                'depth' => 1,
                'poisoned' => false,
            ];

            $result = $fn($db, $resolvedCtx);

            // 0-RTT integrity check on happy path (1-RTT only when strict mode or explicit probe requested).
            self::assertConnectionIntact(
                $db,
                $backendPidProbe,
                queryBackendPid: $strictPidProbeOnCommit || $backendPidProbe !== null,
            );
            $db->commit();

            return $result;
        } catch (Throwable $e) {
            if ($e instanceof TenantConnectionLostException) {
                self::poisonFrameAndHandles($db, $frames[$db]['pdo'] ?? null, $boundPdo, self::extractPdo($db));
            }
            self::safeRollBack($db, 0, $frames[$db]['pdo'] ?? $boundPdo);
            throw $e;
        } finally {
            unset($frames[$db]);
        }
    }

    /**
     * Executes a read-only TenantSqlTransaction (SET TRANSACTION ISOLATION LEVEL ..., READ ONLY first).
     *
     * @template TReturn
     *
     * @param  callable(ConnectionInterface, ScopeContext): TReturn  $fn
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     * @param  (callable(PDO): array{context: ScopeContext, backendPid: int})|null  $customInitializer
     * @return TReturn
     */
    public static function readOnly(
        ConnectionInterface $db,
        ?ScopeContext $ctx,
        callable $fn,
        IsolationLevel $isolation = IsolationLevel::RepeatableRead,
        ?callable $backendPidProbe = null,
        bool $strictPidProbeOnCommit = false,
        ?callable $customInitializer = null,
        bool $strictBackendAffinity = false,
    ): mixed {
        return self::run(
            $db,
            $ctx,
            $fn,
            $isolation,
            true,
            $backendPidProbe,
            $strictPidProbeOnCommit,
            $customInitializer,
            $strictBackendAffinity,
        );
    }

    /**
     * Explicitly verifies that the active transaction connection has not reconnected or changed PG backend PID.
     *
     * @throws TenantConnectionLostException
     */
    public static function assertSameBackend(ConnectionInterface $db): void
    {
        self::assertConnectionIntact($db, queryBackendPid: true);
    }

    /** @return array{sql: string, bindings: list<string>} */
    public static function buildContextCte(ScopeContext $ctx): array
    {
        return TenantContextStatement::build($ctx);
    }

    /**
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     */
    private static function assertConnectionIntact(
        ConnectionInterface $db,
        ?callable $backendPidProbe = null,
        bool $queryBackendPid = false,
    ): void {
        $frame = self::frames()[$db] ?? null;
        if ($frame === null || $frame['poisoned'] || ($frame['pdo'] !== null && self::isPoisoned($frame['pdo']))) {
            throw new TenantConnectionLostException('No intact TenantSqlTransaction frame found for backend verification.');
        }

        try {
            $pdo = self::extractPdo($db);
            if (($frame['pdo'] === null) !== ($pdo === null)
                || ($frame['pdo'] !== null && ($pdo !== $frame['pdo'] || spl_object_id($pdo) !== $frame['pdoId']))) {
                throw new TenantConnectionLostException('Mid-transaction PDO object drift detected.');
            }

            if ($db->transactionLevel() !== $frame['depth'] || ($pdo !== null && ! $pdo->inTransaction())) {
                throw new TenantConnectionLostException('Underlying connection is no longer at the expected transaction level.');
            }

            if ($queryBackendPid) {
                $currentPid = $backendPidProbe !== null
                    ? $backendPidProbe($db)
                    : self::extractBackendPid($db->selectOne('SELECT pg_catalog.pg_backend_pid() AS backend_pid', [], false));

                if ($currentPid === null) {
                    throw new TenantConnectionLostException('Could not verify the active PostgreSQL backend PID.');
                }
                if ($currentPid !== $frame['backendPid']) {
                    throw new TenantConnectionLostException(sprintf(
                        'PostgreSQL backend PID drifted mid-transaction (expected %d, got %d).',
                        $frame['backendPid'],
                        $currentPid,
                    ));
                }
                if (self::extractPdo($db) !== $pdo || $db->transactionLevel() !== $frame['depth']
                    || ($pdo !== null && ! $pdo->inTransaction())) {
                    throw new TenantConnectionLostException('Database connection drifted during backend PID verification.');
                }
            }
        } catch (Throwable $e) {
            self::poisonFrameAndHandles($db, $frame['pdo'], self::extractPdo($db));
            if ($e instanceof TenantConnectionLostException) {
                throw $e;
            }

            throw new TenantConnectionLostException('Failed to verify the active tenant transaction connection.', 0, $e);
        }
    }

    private static function poisonFrameAndHandles(ConnectionInterface $db, ?PDO ...$handles): void
    {
        $frames = self::frames();
        if (isset($frames[$db])) {
            $frame = $frames[$db];
            $frame['poisoned'] = true;
            $frames[$db] = $frame;
        }

        self::poisonHandles(...$handles);
    }

    private static function poisonHandles(?PDO ...$handles): void
    {
        foreach ($handles as $handle) {
            if ($handle !== null) {
                self::markPoisoned($handle);
            }
        }
    }

    private static function extractPdo(ConnectionInterface $db): ?PDO
    {
        if (method_exists($db, 'getRawPdo')) {
            $raw = $db->getRawPdo();

            return $raw instanceof PDO ? $raw : null;
        }

        if (method_exists($db, 'getPdo')) {
            $pdo = $db->getPdo();

            return $pdo instanceof PDO ? $pdo : null;
        }

        return null;
    }

    private static function isBindingOk(mixed $row): bool
    {
        $value = match (true) {
            is_array($row) => $row['binding_ok'] ?? null,
            is_object($row) => $row->binding_ok ?? null,
            default => null,
        };

        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function extractBackendPid(mixed $row): ?int
    {
        $value = match (true) {
            is_array($row) => $row['backend_pid'] ?? null,
            is_object($row) => $row->backend_pid ?? null,
            default => null,
        };

        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private static function safeRollBack(ConnectionInterface $db, int $targetLevel = 0, ?PDO $pdo = null): void
    {
        try {
            $currentPdo = self::extractPdo($db);
            if ($currentPdo !== $pdo) {
                self::poisonFrameAndHandles($db, $pdo, $currentPdo);
                // Laravel resets the transaction depth on replacement. Only the original handle owns this transaction.
                if ($pdo !== null && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                return;
            }

            $level = $db->transactionLevel();
            while ($level > $targetLevel) {
                $db->rollBack();
                $remainingLevel = $db->transactionLevel();
                if ($remainingLevel >= $level) {
                    self::poisonFrameAndHandles($db, $pdo);
                    break;
                }
                $level = $remainingLevel;
            }
        } catch (Throwable) {
            self::poisonFrameAndHandles($db, $pdo);
            // Preserve the original failure when connection rollback itself fails after transport loss.
        }
    }

    /**
     * @return WeakMap<PDO, array{knownBackendPid: ?int, poisoned: bool}>
     */
    private static function transportHealth(): WeakMap
    {
        if (self::$transportHealth === null) {
            self::$transportHealth = new WeakMap;
        }

        return self::$transportHealth;
    }

    /**
     * @return WeakMap<ConnectionInterface, array{
     *     context: ScopeContext,
     *     isolation: ?IsolationLevel,
     *     readOnly: bool,
     *     pdo: ?PDO,
     *     pdoId: ?int,
     *     backendPid: int,
     *     depth: int,
     *     poisoned: bool,
     * }>
     */
    private static function frames(): WeakMap
    {
        if (self::$frames === null) {
            self::$frames = new WeakMap;
        }

        return self::$frames;
    }
}
