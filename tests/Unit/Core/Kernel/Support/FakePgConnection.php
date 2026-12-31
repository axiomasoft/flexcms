<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use Closure;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use stdClass;

/**
 * Deterministic in-memory PostgreSQL connection simulator enforcing:
 * - Strict SET TRANSACTION ISOLATION LEVEL ordering (raises SQLSTATE 25001 if run after SELECT/set_config).
 * - Transaction-local set_config(..., true) GUC storage with savepoint rollback semantics.
 * - Configurable public.tenant_binding row, pg_shdescription ownership comment, and backend PID drift.
 */
final class FakePgConnection extends Connection
{
    private int $txLevel = 0;

    private bool $hasExecutedQueryInTx = false;

    public string $currentIsolation = 'read committed';

    public int $backendPid = 4242;

    public string $databaseName = 'app_test_11223344_acc';

    public ?string $ownershipComment = null;

    /** @var array{singleton: bool, protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string}|null */
    public ?array $tenantBinding = null;

    /** @var list<array{sql: string, bindings: array<int|string, mixed>}> */
    public array $executedStatements = [];

    /** @var array<string, string> */
    public array $transactionGucs = [];

    /** @var array<string, string> */
    public array $sessionGucs = [];

    /** @var list<array<string, string>> */
    private array $gucSavepointStack = [];

    /** @var list<string> */
    public array $committedWrites = [];

    /** @var list<string> */
    private array $stagedWrites = [];

    /** @var list<list<string>> */
    private array $writeSavepointStack = [];

    private PDO $fakePdo;

    public function __construct(?PDO $pdo = null, string $host = '127.0.0.1')
    {
        $this->fakePdo = $pdo ?? new FakePdo;
        parent::__construct($this->fakePdo, $this->databaseName, '', ['driver' => 'pgsql', 'host' => $host]);
    }

    public function getPdo(): PDO
    {
        return $this->fakePdo;
    }

    public function getRawPdo(): PDO
    {
        return $this->fakePdo;
    }

    public function simulateReconnect(?PDO $newPdo = null): void
    {
        $this->fakePdo = $newPdo ?? new FakePdo;
        if ($this->fakePdo instanceof FakePdo) {
            $this->fakePdo->simulatedInTransaction = $this->txLevel > 0;
        }
        $this->backendPid++;
    }

    public function stageWrite(string $marker): void
    {
        $this->stagedWrites[] = $marker;
    }

    /** @param array<array-key, mixed> $bindings */
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
    {
        $this->executedStatements[] = ['sql' => $query, 'bindings' => $bindings];
        if ($this->txLevel > 0) {
            $this->hasExecutedQueryInTx = true;
        }

        if (str_contains($query, 'pg_catalog.shobj_description')) {
            $row = new stdClass;
            $row->database_name = $this->databaseName;
            $row->comment = $this->ownershipComment;

            return $row;
        }

        if (str_contains($query, 'pg_catalog.set_config') && ! str_contains($query, 'WITH binding AS')) {
            $row = new stdClass;
            $readsPrevious = str_contains($query, 'pg_catalog.current_setting');
            $rawGuc = $bindings[0] ?? '';
            $rawVal = $bindings[$readsPrevious ? 2 : 1] ?? '';
            $guc = is_scalar($rawGuc) ? (string) $rawGuc : '';
            $val = is_scalar($rawVal) ? (string) $rawVal : '';
            if ($readsPrevious) {
                $row->previous_token = $this->transactionGucs[$guc] ?? $this->sessionGucs[$guc] ?? null;
            }
            $this->transactionGucs[$guc] = $val;
            $row->token = $val;

            return $row;
        }

        if (str_contains($query, 'WITH binding AS')) {
            $bindingOk = $this->evaluateBinding($query, array_values($bindings));

            // Apply set_config calls in the CTE just like PG 19 does in 1 RTT.
            $idx = 0;
            if (str_contains($query, 'FROM public.tenant_binding b')) {
                if (str_contains($query, 'AND b.protocol =')) {
                    $idx += 4;
                    if (str_contains($query, 'AND b.recovery_generation =')) {
                        $idx++;
                    }
                } else {
                    $idx++;
                }
            }

            // search_path
            $rawSp = $bindings[$idx++] ?? '';
            $this->transactionGucs['search_path'] = is_scalar($rawSp) ? (string) $rawSp : '';
            // 7 core GUCs (pairs of name, value)
            for ($i = 0; $i < 7; $i++) {
                $rawName = $bindings[$idx++] ?? '';
                $rawVal = $bindings[$idx++] ?? '';
                $this->transactionGucs[is_scalar($rawName) ? (string) $rawName : ''] = is_scalar($rawVal) ? (string) $rawVal : '';
            }
            // optional statement_timeout
            if (str_contains($query, "set_config('statement_timeout'")) {
                $rawTimeout = $bindings[$idx++] ?? '';
                $this->transactionGucs['statement_timeout'] = is_scalar($rawTimeout) ? (string) $rawTimeout : '';
            }
            // extension GUCs (pairs of name, value)
            while ($idx + 1 < count($bindings)) {
                $rawExtKey = $bindings[$idx++] ?? '';
                $rawExtVal = $bindings[$idx++] ?? '';
                $this->transactionGucs[is_scalar($rawExtKey) ? (string) $rawExtKey : ''] = is_scalar($rawExtVal) ? (string) $rawExtVal : '';
            }

            $row = new stdClass;
            $row->binding_ok = $bindingOk;
            $row->backend_pid = $this->backendPid;

            return $row;
        }

        if (str_contains($query, 'pg_catalog.pg_backend_pid()')) {
            $row = new stdClass;
            $row->backend_pid = $this->backendPid;

            return $row;
        }

        return null;
    }

    /** @param array<array-key, mixed> $bindings */
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed
    {
        return null;
    }

    /**
     * @param  array<array-key, mixed>  $bindings
     * @param  array<array-key, mixed>  $fetchUsing
     * @return array<int, mixed>
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $this->executedStatements[] = ['sql' => $query, 'bindings' => $bindings];
        if ($this->txLevel > 0) {
            $this->hasExecutedQueryInTx = true;
        }

        return [];
    }

    /** @param array<array-key, mixed> $bindings */
    public function insert($query, $bindings = []): bool
    {
        return $this->statement($query, $bindings);
    }

    /** @param array<array-key, mixed> $bindings */
    public function update($query, $bindings = []): int
    {
        $this->statement($query, $bindings);

        return 1;
    }

    /** @param array<array-key, mixed> $bindings */
    public function delete($query, $bindings = []): int
    {
        $this->statement($query, $bindings);

        return 1;
    }

    /** @param array<array-key, mixed> $bindings */
    public function statement($query, $bindings = []): bool
    {
        $this->executedStatements[] = ['sql' => $query, 'bindings' => $bindings];

        if (stripos($query, 'SET TRANSACTION ISOLATION LEVEL') === 0) {
            if ($this->txLevel <= 0) {
                throw new RuntimeException('SQLSTATE[25P01]: SET TRANSACTION ISOLATION LEVEL called outside transaction.');
            }
            if ($this->hasExecutedQueryInTx) {
                throw new RuntimeException('SQLSTATE[25001]: SET TRANSACTION ISOLATION LEVEL must be called before any query.');
            }
            if (preg_match('/SET TRANSACTION ISOLATION LEVEL\s+([A-Z ]+?)(?:,\s*READ ONLY)?$/i', $query, $m) === 1) {
                $this->currentIsolation = strtolower(trim($m[1]));
            }

            return true;
        }

        if ($this->txLevel > 0) {
            $this->hasExecutedQueryInTx = true;
        }

        return true;
    }

    /** @param array<array-key, mixed> $bindings */
    public function affectingStatement($query, $bindings = []): int
    {
        $this->statement($query, $bindings);

        return 1;
    }

    public function unprepared($query): bool
    {
        return $this->statement($query);
    }

    /**
     * @param  array<array-key, mixed>  $bindings
     * @return array<array-key, mixed>
     */
    public function prepareBindings(array $bindings): array
    {
        return $bindings;
    }

    /** @param  int  $attempts */
    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        $this->beginTransaction();
        try {
            $res = $callback($this);
            $this->commit();

            return $res;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function beginTransaction(): void
    {
        if ($this->txLevel === 0) {
            $this->executedStatements[] = ['sql' => 'BEGIN', 'bindings' => []];
            $this->hasExecutedQueryInTx = false;
            $this->transactionGucs = [];
            $this->stagedWrites = [];
            if ($this->fakePdo instanceof FakePdo) {
                $this->fakePdo->simulatedInTransaction = true;
            }
        } else {
            $this->executedStatements[] = ['sql' => 'SAVEPOINT trans'.($this->txLevel + 1), 'bindings' => []];
            $this->gucSavepointStack[] = $this->transactionGucs;
            $this->writeSavepointStack[] = $this->stagedWrites;
        }

        $this->txLevel++;
    }

    public function commit(): void
    {
        if ($this->txLevel <= 0) {
            return;
        }

        $this->txLevel--;
        if ($this->txLevel === 0) {
            $this->executedStatements[] = ['sql' => 'COMMIT', 'bindings' => []];
            if ($this->fakePdo instanceof FakePdo) {
                $this->fakePdo->simulatedInTransaction = false;
            }
            $this->committedWrites = array_merge($this->committedWrites, $this->stagedWrites);
            $this->stagedWrites = [];
            $this->transactionGucs = [];
            $this->hasExecutedQueryInTx = false;
        } else {
            array_pop($this->gucSavepointStack);
            array_pop($this->writeSavepointStack);
        }
    }

    public function rollBack($toLevel = null): void
    {
        if ($this->txLevel <= 0) {
            return;
        }

        $this->txLevel--;
        if ($this->txLevel === 0) {
            $this->executedStatements[] = ['sql' => 'ROLLBACK', 'bindings' => []];
            if ($this->fakePdo instanceof FakePdo) {
                $this->fakePdo->simulatedInTransaction = false;
            }
            $this->stagedWrites = [];
            $this->transactionGucs = [];
            $this->hasExecutedQueryInTx = false;
            $this->currentIsolation = 'read committed';
        } else {
            $this->executedStatements[] = ['sql' => 'ROLLBACK TO SAVEPOINT trans'.($this->txLevel + 1), 'bindings' => []];
            $this->transactionGucs = array_pop($this->gucSavepointStack) ?? [];
            $this->stagedWrites = array_pop($this->writeSavepointStack) ?? [];
        }
    }

    public function transactionLevel(): int
    {
        return $this->txLevel;
    }

    public function getDatabaseName(): string
    {
        return $this->databaseName;
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function evaluateBinding(string $query, array $bindings): bool
    {
        if (! str_contains($query, 'FROM public.tenant_binding b')) {
            return true;
        }

        if ($this->tenantBinding === null) {
            return false;
        }

        if (! $this->tenantBinding['singleton']) {
            return false;
        }

        if (str_contains($query, 'AND b.protocol =')) {
            $protocol = $bindings[0] ?? null;
            $owner = $bindings[1] ?? null;
            $resourceRef = $bindings[2] ?? null;
            $incarnation = $bindings[3] ?? null;

            $matches = $this->tenantBinding['protocol'] === $protocol
                && $this->tenantBinding['owner_id'] === $owner
                && $this->tenantBinding['resource_ref'] === $resourceRef
                && $this->tenantBinding['incarnation'] === $incarnation;

            if ($matches && str_contains($query, 'AND b.recovery_generation =')) {
                return $this->tenantBinding['recovery_generation'] === ($bindings[4] ?? null);
            }

            return $matches;
        }

        return $this->tenantBinding['incarnation'] === ($bindings[0] ?? null);
    }
}
