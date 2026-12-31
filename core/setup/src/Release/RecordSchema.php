<?php

declare(strict_types=1);

namespace Flex\Setup\Release;

use Flex\Identity\AzGuard\AuthorityConnection;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Execution\CompareSchema;
use Flex\Schema\Execution\PlanSchema;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Migrations\Migrator;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaScope;

/**
 * Runs every registered schema set on two empty databases and records what each migration really creates.
 * Static analysis cannot see the tables of migrations that delegate to a package installer.
 */
final readonly class RecordSchema
{
    /**
     * Modules register their tables in `mod_records`, which belongs to the tenant scope and therefore does
     * not exist yet while the central scope runs.
     */
    private const string UNSUPPORTED_BUCKET = 'central:module';

    public const array CONNECTIONS = ['control' => 'control', 'app' => 'pgsql'];

    public function __construct(
        private SchemaSets $sets,
        private SchemaMigrator $schema,
        private Migrator $migrator,
        private DatabaseManager $databases,
        private Dispatcher $events,
        private Repository $config,
        private AuthorityConnection $authority,
    ) {}

    /**
     * @param  array<string, array{sha256: string, codes: list<string>}>  $approvals  Reviewed incompatible changes by migration.
     * @return array<string, mixed> A schema map with one profile. `omittedSets` lists the sets it cannot install.
     *
     * @throws SchemaPlanException
     */
    public function handle(string $profile, string $releaseId, string $lock, array $approvals): array
    {
        foreach (self::CONNECTIONS as $connection) {
            $this->assertEmpty($this->databases->connection($connection));
        }

        $sets = $connections = $baselines = $prefixes = [];
        foreach (self::CONNECTIONS as $group => $connection) {
            [$groupSets, $final, $steps] = $this->run($group, $connection, $approvals);
            $hashes = $intermediate = [];
            foreach ($groupSets as $set) {
                $prefixes[$set['package']] = array_values(array_unique([...$prefixes[$set['package']] ?? [], ...$this->prefixes($set['migrations'])]));
                foreach ($set['migrations'] as $migration) {
                    $hashes[$migration['migration']] = $migration['sha256'];
                }
            }
            foreach ($steps as $key => $snapshot) {
                $baselines[$snapshot->catalogDigest] = $snapshot->normalizedStructure();
                $intermediate[$key] = $snapshot->catalogDigest;
            }
            $baselines[$final->catalogDigest] = $final->normalizedStructure();
            $connections[$group] = [
                'allowedSetIds' => array_keys($groupSets),
                'migrationHashes' => $hashes,
                'expectedCatalog' => $final->catalogDigest,
                'intermediateCatalogs' => $intermediate,
            ];
            $this->verify($profile, $releaseId, $connection, $groupSets, array_filter($prefixes), $hashes, $final, $steps);
            $sets += $groupSets;
        }

        return [
            'schemaMapVersion' => 'release-schema.v1',
            'profiles' => [$profile => [
                'lockSha256' => $lock,
                'ownerPrefixes' => [],
                'packageTablePrefixes' => array_filter($prefixes),
                'connections' => $connections,
                'sets' => $sets,
                'omittedSets' => $this->omitted(),
            ]],
            'catalogBaselines' => $baselines,
        ];
    }

    /**
     * @param  array<string, array{sha256: string, codes: list<string>}>  $approvals
     * @return array{array<string, array<string, mixed>&array{package: string, migrations: list<array{migration: string, sha256: string, tables: list<string>}>}>, SchemaCatalogSnapshot, array<string, SchemaCatalogSnapshot>}
     */
    private function run(string $group, string $connection, array $approvals): array
    {
        $db = $this->databases->connection($connection);
        $compare = new CompareSchema($this->databases, $this->schema);
        $known = $this->relations($db);
        $created = $steps = $specs = $applied = [];
        /** @var bool $recording */
        $recording = true;
        $this->events->listen(MigrationEnded::class, function (MigrationEnded $event) use ($db, &$known, &$created, &$recording): void {
            if (! $recording || $event->method !== 'up' || $event->name === null) {
                return;
            }
            $now = $this->relations($db);
            $created[$event->name] = array_diff_key($now, $known);
            $known = $now;
        });

        try {
            $buckets = [];
            foreach ($this->sets->all() as $set) {
                if (($set->scope === SchemaScope::Dedicated) === ($group === 'control')) {
                    $buckets[$set->scope->value.':'.$set->lifecycle->value][$set->id()] = $set;
                }
            }
            foreach (PlanSchema::CANONICAL_BUCKET_ORDER as $bucket) {
                if (! isset($buckets[$bucket]) || $bucket === self::UNSUPPORTED_BUCKET) {
                    continue;
                }
                $ids = array_keys($buckets[$bucket]);
                sort($ids, SORT_STRING);
                $this->authority->migrating($connection, fn (): array => $this->schema->migrateSets($ids, $group === 'control' ? null : $connection));
                foreach ($ids as $id) {
                    $specs[$id] = $this->describe($buckets[$bucket][$id], $group, $created, $approvals);
                    array_push($applied, ...array_column($specs[$id]['migrations'], 'migration'));
                }
                sort($applied, SORT_STRING);
                $steps[hash('sha256', json_encode($applied, JSON_THROW_ON_ERROR))] = $compare->captureSnapshot($connection);
            }
        } finally {
            $recording = false;
        }
        if ($steps === []) {
            throw new SchemaPlanException('empty_selection', "No schema set is registered for the '{$group}' database.");
        }

        return [$specs, end($steps), array_slice($steps, 0, -1, true)];
    }

    /**
     * @param  array<string, array<string, string>>  $created
     * @param  array<string, array{sha256: string, codes: list<string>}>  $approvals
     * @return array<string, mixed>&array{package: string, migrations: list<array{migration: string, sha256: string, tables: list<string>}>}
     */
    private function describe(SchemaSet $set, string $group, array $created, array $approvals): array
    {
        $files = glob($set->path.'/*.php');
        $migrations = [];
        foreach ($files !== false ? $files : [] as $file) {
            $name = basename($file, '.php');
            $sha = (string) hash_file('sha256', $file);
            $objects = $created[$name] ?? [];
            $entry = ['migration' => $name, 'sha256' => $sha, 'tables' => array_keys($objects, '', true), 'indexes' => []];
            foreach (array_filter($objects, static fn (string $table): bool => $table !== '') as $index => $table) {
                $entry['indexes'][] = ['name' => $index, 'table' => $table];
            }
            $approval = $approvals[$name] ?? null;
            if ($approval !== null) {
                if (! hash_equals($approval['sha256'], $sha)) {
                    throw new SchemaPlanException('approval_outdated', "Migration '{$name}' changed after its compatibility review.", ['migration' => $name, 'actual' => $sha]);
                }
                $entry['approvedCompatibility'] = $approval['codes'];
            }
            $migrations[] = $entry;
        }

        return [
            'id' => $set->id(),
            'package' => $set->package,
            'name' => $set->name,
            'version' => $set->version,
            'scope' => $set->scope->value,
            'lifecycle' => $set->lifecycle->value,
            'connection' => $group,
            'prerequisiteSets' => $set->prerequisiteSets,
            'migrations' => $migrations,
        ];
    }

    /**
     * The recorded map must satisfy the same planner that every installation runs.
     *
     * @param  array<string, array<string, mixed>>  $sets
     * @param  array<string, list<string>>  $prefixes
     * @param  array<string, string>  $hashes
     * @param  array<string, SchemaCatalogSnapshot>  $steps
     */
    private function verify(string $profile, string $releaseId, string $connection, array $sets, array $prefixes, array $hashes, SchemaCatalogSnapshot $final, array $steps): void
    {
        $database = $this->databases->connection($connection)->getDatabaseName();
        $ids = array_keys($sets);
        $plan = new PlanSchema($this->sets, $this->config, $this->migrator, new SchemaPolicy(
            releaseId: $releaseId,
            profile: $profile,
            expectedDatabase: $database,
            allowedSetIds: $ids,
            frozenMigrationHashes: $hashes,
            packageTablePrefixes: $prefixes,
            expectedCatalog: $final,
            enforceCompatibleExpansionOnly: false,
            expectedSets: $sets,
            intermediateCatalogs: $steps,
        ))->handle($ids, $connection);
        if ($plan->compatibilityIssues !== []) {
            throw new SchemaPlanException(
                'compatibility_review_required',
                'Incompatible schema changes need a reviewed entry in the approvals file.',
                ['issues' => $plan->compatibilityIssues],
            );
        }
        $diff = new CompareSchema($this->databases, $this->schema)->handle($plan);
        if (! $diff->matches) {
            throw new SchemaPlanException('recorded_schema_mismatch', "The recorded '{$connection}' schema does not verify.", ['difference' => $diff->firstDifference]);
        }
    }

    /** @return list<string> */
    public function omitted(): array
    {
        $ids = [];
        foreach ($this->sets->all() as $set) {
            if ($set->scope->value.':'.$set->lifecycle->value === self::UNSUPPORTED_BUCKET) {
                $ids[] = $set->id();
            }
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    private function assertEmpty(Connection $db): void
    {
        if ($this->relations($db) !== []) {
            throw new SchemaPlanException('database_not_empty', "Database '{$db->getDatabaseName()}' must be empty to record a release schema.");
        }
    }

    /** @return array<string, string> Relation name => indexed table, or '' for a table. */
    private function relations(Connection $db): array
    {
        $rows = $db->select("SELECT c.relname AS name, COALESCE(t.relname, '') AS parent
              FROM pg_class c
              JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema()
              LEFT JOIN pg_index i ON i.indexrelid = c.oid
              LEFT JOIN pg_class t ON t.oid = i.indrelid
             WHERE (c.relkind IN ('r', 'p') OR (c.relkind IN ('i', 'I')
                    AND NOT EXISTS (SELECT FROM pg_constraint k WHERE k.conindid = c.oid AND k.contype IN ('p', 'u', 'x'))))
               AND c.relname <> 'migrations'
             ORDER BY c.relname", [], false);
        $relations = [];
        foreach ($rows as $row) {
            if (is_object($row) && is_string($row->name ?? null) && is_string($row->parent ?? null)) {
                $relations[$row->name] = $row->parent;
            }
        }

        return $relations;
    }

    /**
     * @param  list<array{migration: string, sha256: string, tables: list<string>}>  $migrations
     * @return list<string>
     */
    private function prefixes(array $migrations): array
    {
        $prefixes = [];
        foreach ($migrations as $migration) {
            foreach ($migration['tables'] as $table) {
                $separator = strpos($table, '_');
                $prefixes[$separator === false ? $table : substr($table, 0, $separator + 1)] = true;
            }
        }

        return array_keys($prefixes);
    }
}
