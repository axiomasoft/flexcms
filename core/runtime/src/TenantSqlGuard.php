<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Kernel\Database\Sql\SqlStatementAnalysis;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use WeakMap;

final class TenantSqlGuard implements Resettable
{
    /** @var array<string, array<string, array{schema: string, table: string, column: string}>> */
    private array $tables = [];

    /** @var WeakMap<PDO, array<string, bool>> */
    private WeakMap $metadata;

    /** @var WeakMap<Connection, ScopeContext> */
    private WeakMap $contexts;

    public function __construct()
    {
        $this->metadata = new WeakMap;
        $this->contexts = new WeakMap;
    }

    public function reset(): void
    {
        $this->contexts = new WeakMap;
    }

    public function register(string $connection, string $schema, string $table, string $column): void
    {
        foreach ([$schema, $table, $column] as $identifier) {
            if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $identifier) !== 1) {
                throw new InvalidArgumentException('Invalid scoped SQL identifier.');
            }
        }
        $this->tables[$connection][$schema.'.'.$table] = ['schema' => $schema, 'table' => $table, 'column' => $column];
    }

    public function activeContextOrNull(Connection $connection): ?ScopeContext
    {
        if (! TransactionState::isOpen($connection)) {
            return null;
        }

        return $this->contexts[$connection] ?? null;
    }

    /**
     * Batch pre-warms RLS metadata for all registered tables on $connection BEFORE entering a transaction (0 RTT inside TX).
     */
    public function warmUpIfIdle(Connection $connection, PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            return;
        }
        $name = $connection->getName() ?? '';
        $registered = $this->tables[$name] ?? [];
        if ($registered === []) {
            return;
        }

        $cached = $this->metadata[$pdo] ?? [];
        $missing = [];
        foreach ($registered as $target) {
            $key = implode("\0", [$name, $target['schema'], $target['table'], $target['column']]);
            if (! array_key_exists($key, $cached)) {
                $missing[$key] = $target;
            }
        }
        if ($missing === []) {
            return;
        }

        $schemas = '{'.implode(',', array_column($missing, 'schema')).'}';
        $tables = '{'.implode(',', array_column($missing, 'table')).'}';
        $columns = '{'.implode(',', array_column($missing, 'column')).'}';

        $stmt = $pdo->prepare(<<<'SQL'
            SELECT n.nspname AS schema_name, t.relname AS table_name, a.attname AS column_name, a.attnotnull AS required
              FROM ROWS FROM (
                  pg_catalog.unnest(CAST(? AS text[])),
                  pg_catalog.unnest(CAST(? AS text[])),
                  pg_catalog.unnest(CAST(? AS text[]))
              ) AS req(s, tbl, col)
              JOIN pg_catalog.pg_namespace n ON n.nspname = req.s
              JOIN pg_catalog.pg_class t ON t.relnamespace = n.oid AND t.relname = req.tbl
              JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid AND a.attname = req.col
             WHERE a.attnum > 0 AND NOT a.attisdropped
               AND t.relrowsecurity AND t.relforcerowsecurity
            SQL);
        if ($stmt !== false && $stmt->execute([$schemas, $tables, $columns])) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && is_bool($row['required'] ?? null)) {
                    $schemaName = is_string($row['schema_name'] ?? null) ? $row['schema_name'] : '';
                    $tableName = is_string($row['table_name'] ?? null) ? $row['table_name'] : '';
                    $columnName = is_string($row['column_name'] ?? null) ? $row['column_name'] : '';
                    $k = implode("\0", [$name, $schemaName, $tableName, $columnName]);
                    $cached[$k] = $row['required'];
                }
            }
            $this->metadata[$pdo] = $cached;
        }
    }

    /**
     * Matches ONLY actual table references from FROM/JOIN/INTO/UPDATE/DELETE/MERGE/TRUNCATE/LOCK/COPY,
     * respecting schema qualification and active search_path (no false positives on columns/aliases/CTEs).
     *
     * @param  list<string>|null  $searchPath
     * @return list<array{schema: string, table: string, column: string}>
     */
    public function targets(Connection $connection, SqlStatementAnalysis $analysis, ?array $searchPath = null): array
    {
        $name = $connection->getName() ?? '';
        $registered = $this->tables[$name] ?? [];
        if ($registered === [] || $analysis->tableReferences === []) {
            return [];
        }

        $matched = [];
        foreach ($analysis->tableReferences as $ref) {
            if ($ref->schema !== null) {
                $fq = $ref->schema.'.'.$ref->table;
                if (isset($registered[$fq])) {
                    $matched[$fq] = $registered[$fq];
                }

                continue;
            }

            // Unqualified table name: resolve by search_path order if known, otherwise fail-closed across matching schemas.
            if ($searchPath !== null) {
                foreach ($searchPath as $schema) {
                    $fq = $schema.'.'.$ref->table;
                    if (isset($registered[$fq])) {
                        $matched[$fq] = $registered[$fq];
                        break;
                    }
                }
            } else {
                foreach ($registered as $fq => $target) {
                    if ($target['table'] === $ref->table) {
                        $matched[$fq] = $target;
                    }
                }
            }
        }

        return array_values($matched);
    }

    public function context(Connection $connection): ScopeContext
    {
        if ($connection->transactionLevel() <= 0 || ! isset($this->contexts[$connection])) {
            throw new LogicException('Scoped SQL requires an active verified tenant transaction.');
        }

        return $this->contexts[$connection];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @internal Called by the tenant runtime after the kernel admits the tenant transaction.
     */
    public function within(Connection $connection, ScopeContext $context, callable $work): mixed
    {
        if (isset($this->contexts[$connection]) || $connection->transactionLevel() <= 0) {
            throw new LogicException('Invalid scoped SQL frame entry.');
        }
        $this->contexts[$connection] = $context;
        try {
            return $work();
        } finally {
            unset($this->contexts[$connection]);
        }
    }

    /** @param list<array{schema: string, table: string, column: string}> $targets */
    public function assertAllowed(Connection $connection, ScopeContext $context, array $targets): void
    {
        $pdo = $connection->getPdo();
        $cached = $this->metadata[$pdo] ?? [];
        foreach ($targets as ['schema' => $schema, 'table' => $table, 'column' => $column]) {
            if ($context->scopeDescriptor->columnName() !== $column) {
                throw new LogicException('Scope descriptor does not match the registered table.');
            }
            $key = implode("\0", [$connection->getName() ?? '', $schema, $table, $column]);
            if (! array_key_exists($key, $cached)) {
                try {
                    $probe = $pdo->prepare(<<<'SQL'
                        SELECT a.attnotnull AS required
                          FROM pg_catalog.pg_class t
                          JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
                          JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid
                         WHERE n.nspname = ? AND t.relname = ? AND a.attname = ?
                           AND a.attnum > 0 AND NOT a.attisdropped
                           AND t.relrowsecurity AND t.relforcerowsecurity
                        SQL);
                    $executed = $probe !== false && $probe->execute([$schema, $table, $column]);
                } catch (PDOException $e) {
                    // NEVER mask 25P02 (current transaction is aborted) as missing RLS metadata!
                    if (($e->errorInfo[0] ?? $e->getCode()) === '25P02') {
                        throw $e;
                    }
                    throw new LogicException('Scoped table lacks verified RLS metadata.', 0, $e);
                }

                if (! $executed) {
                    $sqlState = $probe !== false ? ($probe->errorCode() ?? $pdo->errorCode()) : $pdo->errorCode();
                    if ($sqlState === '25P02') {
                        $aborted = new PDOException('Current transaction is aborted (25P02).', 0);
                        $aborted->errorInfo = ['25P02', null, 'Current transaction is aborted (25P02).'];
                        throw $aborted;
                    }
                    throw new LogicException('Scoped table lacks verified RLS metadata.');
                }

                $metadata = $probe->fetch(PDO::FETCH_ASSOC);
                if (! is_array($metadata) || ! is_bool($required = $metadata['required'] ?? null)) {
                    throw new LogicException('Scoped table lacks verified RLS metadata.');
                }
                $cached[$key] = $required;
                $this->metadata[$pdo] = $cached;
            }
            if ($context->scopeId === null && ($cached[$key] || ! $context->scopeDescriptor->allowsNullableScope())) {
                throw new LogicException('Registered table requires a non-null scope.');
            }
        }
    }
}
