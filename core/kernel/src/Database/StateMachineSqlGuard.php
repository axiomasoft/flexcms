<?php

declare(strict_types=1);

namespace Flex\Kernel\Database;

use Flex\Kernel\Database\Sql\SqlStatementAnalysis;
use Flex\Kernel\Database\Sql\SqlStatementAnalyzer;
use Flex\Kernel\Runtime\Resettable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Throwable;
use WeakMap;

/**
 * Instance-scoped transaction-local guard token manager enforcing the single-write-path
 * invariant for state transitions across PHP execution and PostgreSQL SQL guards.
 */
final class StateMachineSqlGuard implements Resettable
{
    public const string DEFAULT_GUC_NAME = 'chassis.fsm_guard_token';

    /** @var array<string, list<string>> */
    public const array DEFAULT_PROTECTED_TABLES = [
        '*' => ['status', 'stage_id', 'state'],
    ];

    /** @var array<string, list<string>> */
    public const array DEFAULT_PROTECTED_COLUMNS = self::DEFAULT_PROTECTED_TABLES;

    /**
     * Instance-scoped per-connection frame stack (zero static global state).
     *
     * @var WeakMap<ConnectionInterface, list<array{
     *     entityType: string,
     *     allowedTables: non-empty-list<string>,
     *     token: string,
     *     gucName: string,
     *     previousToken: string,
     * }>>
     */
    private WeakMap $connectionStacks;

    /** @var list<array{entityType: string, allowedTables: non-empty-list<string>, token: string, gucName: string}> */
    private array $localStack = [];

    public function __construct()
    {
        $this->connectionStacks = new WeakMap;
    }

    public function reset(): void
    {
        $this->localStack = [];
        $this->connectionStacks = new WeakMap;
    }

    /**
     * @template TReturn
     *
     * @param  non-empty-list<string>  $allowedTables  Exact table(s) authorized for this transition (e.g. ['sales.deals']); '*' is forbidden.
     * @param  callable(string): TReturn  $callback
     * @return TReturn
     */
    public function runGuarded(
        string $entityType,
        array $allowedTables,
        callable $callback,
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
    ): mixed {
        $token = bin2hex(random_bytes(16));
        $this->enter($entityType, $allowedTables, $token, $db, $gucName);

        $failed = false;
        try {
            return $callback($token);
        } catch (Throwable $e) {
            $failed = true;
            throw $e;
        } finally {
            $this->leave($db, $gucName, $token, $failed);
        }
    }

    /**
     * @param  non-empty-list<string>  $allowedTables
     */
    public function enter(
        string $entityType,
        array $allowedTables,
        string $token,
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
    ): void {
        if ($entityType === '' || $token === '' || $gucName === '') {
            throw new DirectStateMutationException('StateMachineSqlGuard requires non-empty entityType, token, and gucName.');
        }

        $normalizedTables = self::normalizeAllowedTables($allowedTables);

        if ($db !== null) {
            if (! TransactionState::isOpen($db)) {
                throw new DirectStateMutationException('Database-backed state transition must execute inside an active transaction.');
            }

            $row = $db->selectOne(
                <<<'SQL'
                    WITH previous AS MATERIALIZED (
                        SELECT pg_catalog.current_setting(CAST(? AS text), true) AS token
                    )
                    SELECT previous.token AS previous_token,
                           pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token
                      FROM previous
                    SQL,
                [$gucName, $gucName, $token],
                false,
            );

            $stack = $this->connectionStacks[$db] ?? [];
            $stack[] = [
                'entityType' => $entityType,
                'allowedTables' => $normalizedTables,
                'token' => $token,
                'gucName' => $gucName,
                'previousToken' => (string) (((array) $row)['previous_token'] ?? ''),
            ];
            $this->connectionStacks[$db] = $stack;

            return;
        }

        $this->localStack[] = [
            'entityType' => $entityType,
            'allowedTables' => $normalizedTables,
            'token' => $token,
            'gucName' => $gucName,
        ];
    }

    public function leave(
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
        ?string $expectedToken = null,
        bool $unwinding = false,
    ): void {
        if ($db !== null) {
            $stack = $this->connectionStacks[$db] ?? [];
            if ($stack === []) {
                return;
            }

            $frame = $stack[array_key_last($stack)];
            if ($frame['gucName'] !== $gucName || ($expectedToken !== null && ! hash_equals($frame['token'], $expectedToken))) {
                if (! $unwinding) {
                    throw new DirectStateMutationException(sprintf(
                        'StateMachineSqlGuard mismatched leave(): expected GUC "%s" with matching token, got "%s".',
                        $frame['gucName'],
                        $gucName,
                    ));
                }
            }

            array_pop($stack);
            if ($stack === []) {
                unset($this->connectionStacks[$db]);
            } else {
                $this->connectionStacks[$db] = $stack;
            }

            if (TransactionState::isOpen($db)) {
                try {
                    $db->selectOne(
                        'SELECT pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token',
                        [$frame['gucName'], $frame['previousToken']],
                        false,
                    );
                } catch (Throwable $e) {
                    if (! $unwinding && ! self::isAbortedTransactionError($e)) {
                        throw $e;
                    }
                }
            }

            return;
        }

        if ($this->localStack === []) {
            return;
        }

        $frame = $this->localStack[array_key_last($this->localStack)];
        if (! $unwinding && (
            $frame['gucName'] !== $gucName || ($expectedToken !== null && ! hash_equals($frame['token'], $expectedToken))
        )) {
            throw new DirectStateMutationException('StateMachineSqlGuard local stack mismatch on leave().');
        }

        array_pop($this->localStack);
    }

    public function isActive(?ConnectionInterface $db = null): bool
    {
        return $this->currentToken($db) !== null;
    }

    public function currentToken(?ConnectionInterface $db = null): ?string
    {
        $stack = $db !== null ? ($this->connectionStacks[$db] ?? []) : $this->localStack;

        return $stack === [] ? null : $stack[array_key_last($stack)]['token'];
    }

    /**
     * @param  array<string, list<string>>  $protectedTables
     */
    public function protectConnection(Connection $db, array $protectedTables = self::DEFAULT_PROTECTED_TABLES): void
    {
        $db->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use ($protectedTables): void {
            $this->assertQueryAllowed($sql, $connection, $protectedTables);
        });
    }

    /**
     * @param  array<string, list<string>>  $protectedTables
     */
    public function assertQueryAllowed(
        string $sql,
        ?ConnectionInterface $db = null,
        array $protectedTables = self::DEFAULT_PROTECTED_TABLES,
    ): void {
        $this->assertAnalysisAllowed(SqlStatementAnalyzer::analyze($sql), $db, $protectedTables);
    }

    /**
     * Single-pass entrypoint used by SQL guard chains (zero re-tokenization).
     *
     * @param  array<string, list<string>>  $protectedTables
     */
    public function assertAnalysisAllowed(
        SqlStatementAnalysis $analysis,
        ?ConnectionInterface $db = null,
        array $protectedTables = self::DEFAULT_PROTECTED_TABLES,
    ): void {
        if ($analysis->mutations === []) {
            return;
        }

        $activeFrame = $this->activeFrame($db);

        foreach ($analysis->mutations as $mutation) {
            $qualified = $mutation->qualified();
            $protectedCols = $this->resolveProtectedColumns($mutation->schema, $mutation->table, $protectedTables);
            if ($protectedCols === []) {
                continue;
            }

            $mutatedProtected = array_values(array_intersect($mutation->columns, $protectedCols));
            if ($mutatedProtected === []) {
                continue;
            }

            if ($activeFrame !== null && self::frameAuthorizesTable($activeFrame['allowedTables'], $mutation->schema, $mutation->table)) {
                continue;
            }

            throw new DirectStateMutationException(sprintf(
                'Direct SQL mutation of protected state column "%s.%s" outside authorized StateMachine::fire() for this table is forbidden.',
                $qualified,
                $mutatedProtected[0],
            ));
        }
    }

    /**
     * @param  list<string>  $allowedTables
     * @return non-empty-list<string>
     */
    public static function normalizeAllowedTables(array $allowedTables): array
    {
        if ($allowedTables === []) {
            throw new DirectStateMutationException('StateMachineSqlGuard requires at least one explicit allowed table.');
        }

        $unquoted = '[a-zA-Z_][a-zA-Z0-9_$]*';
        $quoted = '"(?:""|[^"\x00])+"';
        $pattern = "/\\A({$unquoted}|{$quoted})(?:\\.({$unquoted}|{$quoted}))?\\z/";

        $out = [];
        foreach ($allowedTables as $table) {
            $trimmed = trim($table);
            if ($trimmed === '' || $trimmed === '*' || preg_match($pattern, $trimmed, $match) !== 1) {
                throw new DirectStateMutationException(sprintf('Invalid allowed table "%s" for StateMachineSqlGuard.', $table));
            }

            $first = self::normalizeAllowedSegment($match[1]);
            $second = isset($match[2]) ? self::normalizeAllowedSegment($match[2]) : null;
            if ($first === '' || ($second !== null && $second === '')) {
                throw new DirectStateMutationException(sprintf('Invalid allowed table "%s" for StateMachineSqlGuard.', $table));
            }

            $schema = $second !== null ? $first : null;
            $tableName = $second ?? $first;
            $out[] = self::encodeTableKey($schema, $tableName);
        }

        return array_values(array_unique($out));
    }

    private static function normalizeAllowedSegment(string $segment): string
    {
        if ($segment[0] === '"') {
            return str_replace('""', '"', substr($segment, 1, -1));
        }

        return strtolower($segment);
    }

    /**
     * @return ?array{entityType: string, allowedTables: non-empty-list<string>, token: string, gucName: string}
     */
    private function activeFrame(?ConnectionInterface $db): ?array
    {
        if ($db !== null) {
            if (! TransactionState::isOpen($db)) {
                return null;
            }
            $stack = $this->connectionStacks[$db] ?? [];

            return $stack === [] ? null : $stack[array_key_last($stack)];
        }

        return $this->localStack === [] ? null : $this->localStack[array_key_last($this->localStack)];
    }

    /**
     * @param  non-empty-list<string>  $allowedTables
     */
    private static function frameAuthorizesTable(array $allowedTables, ?string $schema, string $table): bool
    {
        if ($schema !== null) {
            return in_array(self::encodeTableKey($schema, $table), $allowedTables, true);
        }

        foreach ($allowedTables as $allowed) {
            [, $allowedTable] = self::decodeTableKey($allowed);
            if ($allowedTable === $table) {
                return true;
            }
        }

        return false;
    }

    private static function encodeTableKey(?string $schema, string $table): string
    {
        return json_encode([$schema, $table], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private static function decodeTableKey(string $key): array
    {
        /** @var array{0: ?string, 1: string} $decoded */
        $decoded = json_decode($key, true, 3, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param  array<string, list<string>>  $protectedTables
     * @return list<string>
     */
    private function resolveProtectedColumns(?string $schema, string $table, array $protectedTables): array
    {
        $qualified = $schema !== null ? $schema.'.'.$table : $table;
        $quotedTable = '"'.str_replace('"', '""', $table).'"';
        $quotedQualified = $schema !== null
            ? '"'.str_replace('"', '""', $schema).'".'.$quotedTable
            : $quotedTable;

        $columns = array_merge(
            $protectedTables['*'] ?? [],
            $protectedTables[$qualified] ?? [],
            $protectedTables[$table] ?? [],
            $protectedTables[$quotedQualified] ?? [],
            $protectedTables[$quotedTable] ?? [],
        );

        if ($schema !== null) {
            $quotedSchema = '"'.str_replace('"', '""', $schema).'"';
            $columns = array_merge(
                $columns,
                $protectedTables[$quotedSchema.'.'.$table] ?? [],
                $protectedTables[$schema.'.'.$quotedTable] ?? [],
            );
        }

        return array_values(array_unique(array_map('strtolower', $columns)));
    }

    private static function isAbortedTransactionError(Throwable $e): bool
    {
        return (string) $e->getCode() === '25P02' || str_contains($e->getMessage(), '25P02');
    }
}
