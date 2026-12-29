<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Registry\VersionedModuleStateReader;
use Packman\Modules\Enums\Lifecycle\ModuleState;
use stdClass;
use WeakMap;

/**
 * DB-backed {@see VersionedModuleStateReader}: reads the enabled set straight from
 * `mod_modules`. `$ctx` allows per-tenant/account connection or scoping.
 * `$connection` is null (app default) unless a caller pins an explicit name.
 *
 * @internal spec: P1.5, D13
 */
#[Internal]
final readonly class DatabaseModuleStateReader implements VersionedModuleStateReader
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ?string $connection = null,
        private string $modulesTable = 'mod_modules',
        private string $lifecycleLogTable = 'mod_lifecycle_log',
    ) {}

    public function versionFor(ContextScopeInterface $ctx): int
    {
        $connection = $this->connections->connection($this->connection);

        if ($connection instanceof Connection) {
            $tableKey = $connection->getDatabaseName().':'.$this->lifecycleLogTable;

            // Inside an open transaction (especially PostgreSQL), probing a missing table directly
            // would abort the transaction; memoize positive existence checks per connection/table.
            if ($connection->transactionLevel() > 0 && ! self::isTableVerified($connection, $tableKey)) {
                if (! $connection->getSchemaBuilder()->hasTable($this->lifecycleLogTable)) {
                    return 0;
                }

                self::markTableVerified($connection, $tableKey);
            }
        }

        try {
            $count = $connection->table($this->lifecycleLogTable)->count();

            if ($connection instanceof Connection) {
                self::markTableVerified($connection, $connection->getDatabaseName().':'.$this->lifecycleLogTable);
            }

            return $count;
        } catch (QueryException $exception) {
            if (self::isMissingTable($exception)) {
                if ($connection instanceof Connection) {
                    self::forgetTableVerified($connection, $connection->getDatabaseName().':'.$this->lifecycleLogTable);
                }

                return 0;
            }

            throw $exception;
        }
    }

    /** @return array<string, array{state: string, edition: string}> */
    public function enabledFor(ContextScopeInterface $ctx): array
    {
        return $this->connections->connection($this->connection)->table($this->modulesTable)
            ->where('state', ModuleState::Enabled->value)
            ->get(['name', 'state', 'edition'])
            ->mapWithKeys(static function (stdClass $row): array {
                assert(is_string($row->name) && is_string($row->state) && is_string($row->edition));

                return [$row->name => ['state' => $row->state, 'edition' => $row->edition]];
            })
            ->all();
    }

    private static function isMissingTable(QueryException $exception): bool
    {
        $sqlState = is_array($exception->errorInfo) && isset($exception->errorInfo[0]) && is_string($exception->errorInfo[0])
            ? $exception->errorInfo[0]
            : (string) $exception->getCode();

        if ($sqlState === '42P01' || $sqlState === '42S02') {
            return true;
        }

        return $sqlState === 'HY000' && stripos($exception->getMessage(), 'no such table') !== false;
    }

    /** @return WeakMap<Connection, array<string, true>> */
    private static function verifiedTables(): WeakMap
    {
        /** @var WeakMap<Connection, array<string, true>>|null $verified */
        static $verified = null;

        if (! $verified instanceof WeakMap) {
            /** @var WeakMap<Connection, array<string, true>> $map */
            $map = new WeakMap;
            $verified = $map;
        }

        return $verified;
    }

    private static function isTableVerified(Connection $connection, string $tableKey): bool
    {
        $verified = self::verifiedTables();

        return $verified->offsetExists($connection) && isset($verified->offsetGet($connection)[$tableKey]);
    }

    private static function markTableVerified(Connection $connection, string $tableKey): void
    {
        $verified = self::verifiedTables();
        $entries = $verified->offsetExists($connection) ? $verified->offsetGet($connection) : [];
        $entries[$tableKey] = true;
        $verified->offsetSet($connection, $entries);
    }

    private static function forgetTableVerified(Connection $connection, string $tableKey): void
    {
        $verified = self::verifiedTables();

        if (! $verified->offsetExists($connection)) {
            return;
        }

        $entries = $verified->offsetGet($connection);
        unset($entries[$tableKey]);
        $verified->offsetSet($connection, $entries);
    }
}
