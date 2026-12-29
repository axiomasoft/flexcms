<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Closure;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Events\Dispatcher;
use Illuminate\Events\QueuedClosure;
use Illuminate\Support\Testing\Fakes\EventFake;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use stdClass;
use Throwable;

/**
 * Shared ownership boundary for lifecycle and template module migrations.
 *
 * @phpstan-type SchemaSnapshot array{
 *     tables: array<string, int>,
 *     tableKinds: array<string, string>,
 *     tableOids: array<int, true>,
 *     tableByOid: array<int, string>,
 *     columns: array<string, bool>,
 *     indexes: array<string, string>,
 *     indexOids: array<int, true>,
 *     indexMeta: array<string, array{oid: int, kind: string}>,
 *     indexByOid: array<int, string>,
 *     indexParents: array<int, string>,
 *     tablePartitionEdges: array<string, true>,
 *     indexPartitionEdges: array<string, true>,
 * }
 */
#[Internal]
final readonly class ModuleMigrationClaims
{
    private Dispatcher $events;

    /**
     * Listeners are attached to and removed from the concrete Laravel dispatcher. `Event::fake()`
     * wraps it: listen() is forwarded but forget() is a no-op, so the wrapped instance is used.
     */
    public function __construct(
        private Connection $connection,
        private RecordsRegistrar $records,
        EventDispatcher $events,
        private string $recordsTable = 'mod_records',
    ) {
        $concrete = $events instanceof EventFake ? $events->dispatcher : $events;

        if (! $concrete instanceof Dispatcher) {
            throw new LogicException('Module schema ownership requires the Laravel event dispatcher.');
        }

        $this->events = $concrete;
    }

    /**
     * @param  Closure(Migration):?string  $moduleForMigration
     *                                                          Auto-claim wrapper: snapshots the schema around each `up()` and
     *                                                          attributes the new tables/columns/indexes to $module. Claims are written
     *                                                          in creation order (tables by pg_class.oid), so the bigserial `seq` on
     *                                                          `mod_records` encodes creation order and purge is FK-safe. The listeners
     *                                                          are removed by identity in `finally`, preserving application listeners,
     *                                                          including listeners registered during a migration.
     *
     * @internal spec: D41
     */
    public function run(Closure $moduleForMigration, Closure $run): ?Throwable
    {
        $events = $this->events;
        $module = null;

        /** @var SchemaSnapshot|null $snapshot */
        $snapshot = null;
        /** @var SchemaSnapshot|null $lastSnapshot */
        $lastSnapshot = null;

        $started = function (MigrationStarted $event) use (&$snapshot, &$lastSnapshot, &$module, $moduleForMigration): void {
            if ($event->method === 'up') {
                $module = $moduleForMigration($event->migration);

                if ($module === null) {
                    $snapshot = null;
                    $lastSnapshot = null;

                    return;
                }

                $snapshot = $lastSnapshot ?? $this->schemaSnapshot();
                $lastSnapshot = null;
            }
        };

        $ended = function (MigrationEnded $event) use (&$snapshot, &$lastSnapshot, &$module): void {
            if ($event->method !== 'up' || $snapshot === null || $module === null) {
                return;
            }

            $after = $this->schemaSnapshot();
            $this->claimSchemaDelta(module: $module, before: $snapshot, after: $after);
            $snapshot = null;
            $lastSnapshot = $after;
        };

        $events->listen(MigrationStarted::class, $started);
        $events->listen(MigrationEnded::class, $ended);

        try {
            $run();

            return null;
        } catch (Throwable $error) {
            return $error;
        } finally {
            foreach ([MigrationStarted::class => $started, MigrationEnded::class => $ended] as $event => $owned) {
                $listeners = $events->getRawListeners()[$event] ?? [];
                assert(is_array($listeners));
                $events->forget($event);
                foreach ($listeners as $listener) {
                    assert(is_callable($listener) || is_string($listener) || is_array($listener) || $listener instanceof QueuedClosure);

                    if ($listener !== $owned) {
                        if (is_string($listener)) {
                            $this->restoreStringListener(events: $events, event: $event, listener: $listener);
                        } else {
                            $events->listen($event, $listener);
                        }
                    }
                }
            }
        }
    }

    private function restoreStringListener(EventDispatcher $events, string $event, string $listener): void
    {
        // The interface accepts Laravel's Class@method form; the concrete PHPDoc only lists class-string.
        $events->listen($event, $listener);
    }

    /**
     * @param  SchemaSnapshot  $before
     * @param  SchemaSnapshot  $after
     */
    private function claimSchemaDelta(string $module, array $before, array $after): void
    {
        // New tables first, in creation (oid) order — a child table created
        // after its parent gets the higher seq and therefore drops first.
        $newTables = array_diff_key($after['tables'], $before['tables']);
        asort($newTables);

        $newIndexes = array_diff_key($after['indexes'], $before['indexes']);

        $this->assertNoForeignTablePartitions($module, $newTables, $before, $after);
        $this->assertNoForeignIndexPartitions($module, $newIndexes, $before, $after);

        foreach (array_keys($newTables) as $table) {
            $this->records->claim(module: $module, recordType: 'table', reference: $table);
        }

        // Columns added to a table that ALREADY existed (cross-module extension
        // — a module adds a column to another module's table). Columns of
        // a brand-new table need no separate claim: dropping the table drops
        // them.
        foreach (array_keys($after['columns']) as $key) {
            if (isset($before['columns'][$key])) {
                continue;
            }

            $table = explode('.', $key, 2)[0];

            if (isset($before['tables'][$table])) {
                $this->records->claim(module: $module, recordType: 'column', reference: $key);
            }
        }

        // Indexes created on a pre-existing table (same reasoning as columns).
        // Skip attached child partition indexes: PostgreSQL drops children with
        // their parent partitioned index and rejects dropping a child index directly (2BP01).
        foreach ($newIndexes as $index => $table) {
            if (! isset($before['tables'][$table])) {
                continue;
            }

            $indexOid = $after['indexMeta'][$index]['oid'] ?? null;

            if ($indexOid !== null && isset($after['indexParents'][$indexOid])) {
                continue;
            }

            $this->records->claim(module: $module, recordType: 'index', reference: $index);
        }
    }

    /**
     * Current-schema tables (name → oid), columns ("table.column" → true) and
     * indexes (name → table) on the module connection. oid is a monotonic
     * creation-order proxy (pg_class); index/column membership lets the diff
     * tell a brand-new table apart from an extension of an existing one.
     *
     * @return array{tables: array<string, int>, columns: array<string, bool>, indexes: array<string, string>}
     */
    public function schemaObjects(): array
    {
        $snapshot = $this->schemaSnapshot();

        return [
            'tables' => $snapshot['tables'],
            'columns' => $snapshot['columns'],
            'indexes' => $snapshot['indexes'],
        ];
    }

    /** @return SchemaSnapshot */
    private function schemaSnapshot(): array
    {
        $connection = $this->connection;

        $tables = [];
        $tableKinds = [];
        $tableByOid = [];
        $tableOids = [];
        $indexOids = [];

        foreach ($connection->select("select c.oid::bigint as oid, c.relname as name, c.relkind::text as kind, (n.nspname = current_schema()) as in_current_schema from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind in ('r', 'p', 'f', 'i', 'I')") as $row) {
            assert($row instanceof stdClass && (is_int($row->oid) || is_numeric($row->oid)) && is_string($row->name) && is_string($row->kind));
            $oid = (int) $row->oid;
            $kind = $row->kind;
            $inCurrentSchema = (bool) $row->in_current_schema;

            if ($kind === 'i' || $kind === 'I') {
                $indexOids[$oid] = true;
            } else {
                $tableOids[$oid] = true;

                if ($inCurrentSchema && ($kind === 'r' || $kind === 'p')) {
                    $tables[$row->name] = $oid;
                    $tableKinds[$row->name] = $kind;
                    $tableByOid[$oid] = $row->name;
                }
            }
        }

        $columns = [];

        foreach ($connection->select("select c.relname as table_name, a.attname as column_name from pg_attribute a join pg_class c on c.oid = a.attrelid join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relkind in ('r', 'p', 'v', 'm', 'f') and a.attnum > 0 and not a.attisdropped") as $row) {
            assert($row instanceof stdClass && is_string($row->table_name) && is_string($row->column_name));
            $columns[$row->table_name.'.'.$row->column_name] = true;
        }

        $indexes = [];
        $indexMeta = [];
        $indexByOid = [];

        foreach ($connection->select("select i.relname as name, t.relname as tbl, i.oid::bigint as oid, i.relkind::text as kind from pg_class i join pg_index ix on ix.indexrelid = i.oid join pg_class t on t.oid = ix.indrelid join pg_namespace n on n.oid = i.relnamespace where i.relkind in ('i', 'I') and n.nspname = current_schema()") as $row) {
            assert($row instanceof stdClass && is_string($row->name) && is_string($row->tbl) && (is_int($row->oid) || is_numeric($row->oid)) && is_string($row->kind));
            $oid = (int) $row->oid;
            $indexes[$row->name] = $row->tbl;
            $indexMeta[$row->name] = ['oid' => $oid, 'kind' => $row->kind];
            $indexByOid[$oid] = $row->name;
        }

        $indexParents = [];
        $tablePartitionEdges = [];
        $indexPartitionEdges = [];

        foreach ($connection->select("select i.inhparent::bigint as parent_oid, i.inhrelid::bigint as child_oid, p.relkind::text as parent_kind, p.relname as parent_name, (pn.nspname = current_schema()) as parent_in_current_schema from pg_inherits i join pg_class p on p.oid = i.inhparent join pg_namespace pn on pn.oid = p.relnamespace join pg_class c on c.oid = i.inhrelid where p.relkind in ('p', 'I') and c.relispartition") as $row) {
            assert($row instanceof stdClass && (is_int($row->parent_oid) || is_numeric($row->parent_oid)) && (is_int($row->child_oid) || is_numeric($row->child_oid)) && is_string($row->parent_kind) && is_string($row->parent_name));
            $parentOid = (int) $row->parent_oid;
            $childOid = (int) $row->child_oid;
            $edge = $parentOid.':'.$childOid;

            if ($row->parent_kind === 'p') {
                $tablePartitionEdges[$edge] = true;
            } else {
                $indexPartitionEdges[$edge] = true;

                if ((bool) $row->parent_in_current_schema) {
                    $indexParents[$childOid] = $row->parent_name;
                }
            }
        }

        return [
            'tables' => $tables,
            'tableKinds' => $tableKinds,
            'tableOids' => $tableOids,
            'tableByOid' => $tableByOid,
            'columns' => $columns,
            'indexes' => $indexes,
            'indexOids' => $indexOids,
            'indexMeta' => $indexMeta,
            'indexByOid' => $indexByOid,
            'indexParents' => $indexParents,
            'tablePartitionEdges' => $tablePartitionEdges,
            'indexPartitionEdges' => $indexPartitionEdges,
        ];
    }

    /**
     * @param  array<string, int>  $newTables
     * @param  SchemaSnapshot  $before
     * @param  SchemaSnapshot  $after
     */
    private function assertNoForeignTablePartitions(string $module, array $newTables, array $before, array $after): void
    {
        $partitionedParents = [];

        foreach (array_keys($newTables) as $table) {
            if (($after['tableKinds'][$table] ?? null) === 'p') {
                $partitionedParents[$table] = true;
            }
        }

        foreach (array_keys(array_diff_key($after['tablePartitionEdges'], $before['tablePartitionEdges'])) as $edge) {
            $parentOid = (int) explode(':', $edge, 2)[0];
            $parentName = $after['tableByOid'][$parentOid] ?? null;

            if ($parentName !== null && ($after['tableKinds'][$parentName] ?? null) === 'p' && (isset($newTables[$parentName]) || $this->isExclusivelyOwned($module, 'table', $parentName))) {
                $partitionedParents[$parentName] = true;
            }
        }

        foreach (array_keys($partitionedParents) as $parent) {
            $descendants = $this->connection->select(
                "with recursive descendants as (
                    select i.inhrelid as oid
                    from pg_inherits i
                    join pg_class p on p.oid = i.inhparent
                    join pg_namespace pn on pn.oid = p.relnamespace
                    join pg_class c on c.oid = i.inhrelid
                    where p.relname = ?
                      and p.relkind = 'p'
                      and pn.nspname = current_schema()
                      and c.relispartition
                    union
                    select i.inhrelid as oid
                    from pg_inherits i
                    join descendants d on d.oid = i.inhparent
                    join pg_class c on c.oid = i.inhrelid
                    where c.relispartition
                )
                select cn.nspname as schema_name, c.relname as name, c.oid::bigint as oid, current_schema() as current_schema
                from descendants d
                join pg_class c on c.oid = d.oid
                join pg_namespace cn on cn.oid = c.relnamespace",
                [$parent],
            );

            foreach ($descendants as $row) {
                assert($row instanceof stdClass && is_string($row->schema_name) && is_string($row->name) && (is_int($row->oid) || is_numeric($row->oid)) && is_string($row->current_schema));
                $oid = (int) $row->oid;
                $inCurrentSchema = $row->schema_name === $row->current_schema;

                if ($inCurrentSchema && isset($newTables[$row->name]) && ! isset($before['tableOids'][$oid])) {
                    continue;
                }

                if ($inCurrentSchema && $this->isExclusivelyOwned($module, 'table', $row->name)) {
                    continue;
                }

                throw new LogicException(sprintf(
                    'Module [%s] migration attached unowned partition [%s.%s] to partitioned table [%s].',
                    $module,
                    $row->schema_name,
                    $row->name,
                    $parent,
                ));
            }
        }
    }

    /**
     * @param  array<string, string>  $newIndexes
     * @param  SchemaSnapshot  $before
     * @param  SchemaSnapshot  $after
     */
    private function assertNoForeignIndexPartitions(string $module, array $newIndexes, array $before, array $after): void
    {
        $partitionedIndexes = [];

        foreach (array_keys($newIndexes) as $index) {
            if (($after['indexMeta'][$index]['kind'] ?? null) === 'I') {
                $partitionedIndexes[$index] = true;
            }
        }

        foreach (array_keys(array_diff_key($after['indexPartitionEdges'], $before['indexPartitionEdges'])) as $edge) {
            $parentOid = (int) explode(':', $edge, 2)[0];
            $parentName = $after['indexByOid'][$parentOid] ?? null;

            if ($parentName !== null && ($after['indexMeta'][$parentName]['kind'] ?? null) === 'I' && (isset($newIndexes[$parentName]) || $this->isExclusivelyOwned($module, 'index', $parentName))) {
                $partitionedIndexes[$parentName] = true;
            }
        }

        foreach (array_keys($partitionedIndexes) as $parentIndex) {
            $descendants = $this->connection->select(
                "with recursive descendants as (
                    select i.inhrelid as oid
                    from pg_inherits i
                    join pg_class p on p.oid = i.inhparent
                    join pg_namespace pn on pn.oid = p.relnamespace
                    join pg_class c on c.oid = i.inhrelid
                    where p.relname = ?
                      and p.relkind = 'I'
                      and pn.nspname = current_schema()
                      and c.relispartition
                    union
                    select i.inhrelid as oid
                    from pg_inherits i
                    join descendants d on d.oid = i.inhparent
                    join pg_class c on c.oid = i.inhrelid
                    where c.relispartition
                )
                select cn.nspname as schema_name, c.relname as name, tn.nspname as table_schema, t.relname as table_name, c.oid::bigint as oid, current_schema() as current_schema
                from descendants d
                join pg_class c on c.oid = d.oid
                join pg_namespace cn on cn.oid = c.relnamespace
                join pg_index ix on ix.indexrelid = c.oid
                join pg_class t on t.oid = ix.indrelid
                join pg_namespace tn on tn.oid = t.relnamespace",
                [$parentIndex],
            );

            foreach ($descendants as $row) {
                assert($row instanceof stdClass && is_string($row->schema_name) && is_string($row->name) && is_string($row->table_schema) && is_string($row->table_name) && (is_int($row->oid) || is_numeric($row->oid)) && is_string($row->current_schema));
                $oid = (int) $row->oid;
                $inCurrentSchema = $row->schema_name === $row->current_schema && $row->table_schema === $row->current_schema;

                if (! $inCurrentSchema) {
                    throw new LogicException(sprintf(
                        'Module [%s] migration attached cross-schema partition index [%s.%s] to partitioned index [%s].',
                        $module,
                        $row->schema_name,
                        $row->name,
                        $parentIndex,
                    ));
                }

                if (! isset($before['indexOids'][$oid])) {
                    continue;
                }

                if ($this->isIndexOwnedByModule($module, $row->name, $row->table_name)) {
                    continue;
                }

                throw new LogicException(sprintf(
                    'Module [%s] migration attached pre-existing unowned index [%s.%s] to partitioned index [%s].',
                    $module,
                    $row->schema_name,
                    $row->name,
                    $parentIndex,
                ));
            }
        }
    }

    private function isExclusivelyOwned(string $module, string $recordType, string $reference): bool
    {
        $owners = $this->connection->table($this->recordsTable)
            ->where('record_type', $recordType)
            ->where('reference', $reference)
            ->pluck('module_name')
            ->all();

        return $owners === [$module];
    }

    private function isIndexOwnedByModule(string $module, string $indexName, string $tableName): bool
    {
        $indexOwners = $this->connection->table($this->recordsTable)
            ->where('record_type', 'index')
            ->where('reference', $indexName)
            ->pluck('module_name')
            ->all();

        if ($indexOwners !== []) {
            return $indexOwners === [$module];
        }

        return $this->isExclusivelyOwned($module, 'table', $tableName);
    }
}
