<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexCMS\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\Connection;
use RuntimeException;
use WeakMap;

final class SqlGuardChain
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $attached;

    /** @var array<string, array<string, list<string>>> */
    private array $stateTables = [];

    /** @var array<string, bool> */
    private array $wildcardDisabled = [];

    public function __construct(
        private readonly ScopeAncestrySqlGuard $ancestry,
        private readonly StateMachineSqlGuard $stateMachine,
        private readonly TenantSqlGuard $tenant,
    ) {
        $this->attached = new WeakMap;
    }

    /** @param list<string> $columns */
    public function protectState(string $connection, string $table, array $columns): void
    {
        $normalized = strtolower(trim($table));
        $existing = $this->stateTables[$connection][$normalized] ?? [];
        $this->stateTables[$connection][$normalized] = array_values(array_unique([
            ...$existing,
            ...array_map('strtolower', $columns),
        ]));
    }

    public function disableDefaultWildcardProtection(string $connection): void
    {
        $this->wildcardDisabled[$connection] = true;
    }

    public function attach(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql' || isset($this->attached[$connection])) {
            return;
        }
        $this->attached[$connection] = true;

        $connection->beforeStartingTransaction(function (Connection $db): void {
            if ($db->pretending()) {
                return;
            }
            $this->verify($db);
        });

        $connection->beforeExecuting(function (string $sql, array $bindings, Connection $db): void {
            if ($db->pretending()) {
                return;
            }
            $this->verify($db);

            // SINGLE PASS SQL ANALYSIS (replaces SqlTokens + SqlMutationColumns)
            $analysis = SqlStatementAnalyzer::analyze($sql);

            $context = $this->tenant->activeContextOrNull($db);
            $targets = $this->tenant->targets($db, $analysis, $context?->searchPath->schemas);
            if ($targets !== []) {
                $context ??= $this->tenant->context($db); // Fail-closed if scoped table touched outside TX
                $this->ancestry->assertAllowed($context);
            }

            $connName = $db->getName() ?? '';
            $protected = $this->effectiveProtectedTables($connName);
            $this->stateMachine->assertAnalysisAllowed($analysis, $db, $protected);

            if ($targets !== []) {
                $this->tenant->assertAllowed($db, $context, $targets);
            }
        });
    }

    /** @return array<string, list<string>> */
    private function effectiveProtectedTables(string $connectionName): array
    {
        $configured = $this->stateTables[$connectionName] ?? [];
        if ($this->wildcardDisabled[$connectionName] ?? false) {
            return $configured;
        }

        $merged = StateMachineSqlGuard::DEFAULT_PROTECTED_TABLES;
        foreach ($configured as $table => $cols) {
            $merged[$table] = array_values(array_unique([...($merged[$table] ?? []), ...$cols]));
        }

        return $merged;
    }

    private function verify(Connection $db): void
    {
        $database = $db->getDatabaseName();
        $username = $db->getConfig('username');
        if ($database === '' || ! is_string($username) || $username === '') {
            throw new RuntimeException('A named PostgreSQL database and explicit login role are required.');
        }

        $pdos = [$db->getPdo()];
        if ($db->getRawReadPdo() !== null) {
            $pdos[] = $db->getReadPdo();
        }

        $restricted = str_ends_with($username, '_runtime') || str_ends_with($username, '_worker');
        foreach ($pdos as $pdo) {
            PostgresIdentity::verifyOnce($pdo, $database, $username, $restricted);
            $this->tenant->warmUpIfIdle($db, $pdo);
        }
    }
}
