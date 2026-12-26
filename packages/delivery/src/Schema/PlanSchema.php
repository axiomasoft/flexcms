<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Migrations\Migrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Compiler\ConstraintNames;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Exceptions\SchemaSetException;
use Packman\Schema\SchemaMigrationGuard;

/**
 * Validates and builds an immutable, connection-scoped SchemaPlan before any DDL runs.
 */
final readonly class PlanSchema
{
    public function __construct(
        private SchemaSets $sets,
        private Repository $config,
        private Migrator $migrator,
        private SchemaPolicy $policy,
        private MigrationStaticAnalyzer $analyzer = new MigrationStaticAnalyzer(),
        private bool $moduleBoundaryAvailable = true,
        private ?string $modulePrerequisiteSetId = 'axiomasoft/packman-modules:tenant',
    ) {}

    /**
     * @param  list<string>  $setIds
     *
     * @throws SchemaPlanException
     */
    public function handle(array $setIds, string $connection): SchemaPlan
    {
        $this->assertAutoLoadDisabled();

        if ($setIds === []) {
            throw new SchemaPlanException('empty_selection', 'At least one SchemaSet ID must be specified.');
        }

        if ($this->policy->expectedDatabase === '') {
            throw new SchemaPlanException('missing_expected_database', 'SchemaPolicy must declare expectedDatabase.');
        }

        $prefixOwners = $this->validateOwnerPrefixes($this->policy->ownerPrefixes);

        // Resolve requested sets and validate allowlist + connection + driver + release manifest metadata.
        $allowedLookup = array_fill_keys($this->policy->allowedSetIds, true);
        $resolved = [];
        foreach (array_values(array_unique($setIds)) as $id) {
            if (! isset($allowedLookup[$id])) {
                throw new SchemaPlanException(
                    'disallowed_set',
                    "SchemaSet '{$id}' is not permitted in profile '{$this->policy->profile}' release manifest.",
                    ['setId' => $id, 'profile' => $this->policy->profile],
                );
            }
            try {
                $set = $this->sets->get($id);
            } catch (SchemaSetException $e) {
                throw new SchemaPlanException(
                    'unknown_set',
                    "SchemaSet '{$id}' is not registered in SchemaSets.",
                    ['setId' => $id],
                    $e,
                );
            }
            $this->validateSetBasics($set, $connection);
            $resolved[$set->id()] = $set;
        }

        // Expand prerequisites (including implicit packman-modules:tenant for Tenant Module sets) and detect cycles.
        $levels = [];
        $visiting = [];
        foreach (array_values($resolved) as $set) {
            $this->resolveDependencies($set, $connection, $allowedLookup, $resolved, $levels, $visiting);
        }

        // Verify ModuleMigrationBoundary availability if any Module set is selected.
        foreach ($resolved as $set) {
            if ($set->lifecycle === SchemaLifecycle::Module && ! $this->moduleBoundaryAvailable) {
                throw new SchemaPlanException(
                    'boundary_order_error',
                    "Module SchemaSet '{$set->id()}' requires ModuleMigrationBoundary to be registered before SchemaMigrator is resolved.",
                    ['setId' => $set->id()],
                );
            }
        }

        // Group sets in canonical host order: Dedicated Platform -> Central Platform -> Tenant Platform -> Tenant Module -> Central Module
        $bucketOrder = [
            'dedicated:platform',
            'central:platform',
            'tenant:platform',
            'tenant:module',
            'central:module',
        ];
        $buckets = [];
        foreach ($resolved as $set) {
            $key = $set->scope->value.':'.$set->lifecycle->value;
            $buckets[$key][$set->id()] = $set;
        }

        $groups = [];
        $migrations = [];
        $seenMigrationNames = [];
        $tableOwners = [];
        $indexOwners = [];
        $tableCreatedAtIndex = [];
        $setDirectories = [];
        $compatibilityIssues = [];

        foreach ($bucketOrder as $bucketKey) {
            if (! isset($buckets[$bucketKey])) {
                continue;
            }
            $bucketSets = $buckets[$bucketKey];

            // Compute topological batches inside this (scope, lifecycle) group.
            $byLevel = [];
            foreach ($bucketSets as $id => $set) {
                $byLevel[$levels[$id] ?? 0][$id] = $set;
            }
            ksort($byLevel, SORT_NUMERIC);

            $batches = [];
            $orderedSetIds = [];
            $firstSet = reset($bucketSets);
            assert($firstSet instanceof SchemaSet);

            foreach ($byLevel as $levelSets) {
                ksort($levelSets, SORT_STRING);
                $batchIds = array_keys($levelSets);
                $batches[] = $batchIds;
                foreach ($levelSets as $set) {
                    $orderedSetIds[] = $set->id();
                    $realDir = realpath($set->path);
                    assert(is_string($realDir));
                    $setDirectories[$set->id()] = $realDir;
                    $this->inspectSetMigrations(
                        $set,
                        $connection,
                        $prefixOwners,
                        $seenMigrationNames,
                        $tableOwners,
                        $indexOwners,
                        $tableCreatedAtIndex,
                        $migrations,
                        $compatibilityIssues,
                    );
                }
            }

            $groups[] = [
                'scope' => $firstSet->scope->value,
                'lifecycle' => $firstSet->lifecycle->value,
                'connection' => $connection,
                'setIds' => $orderedSetIds,
                'batches' => $batches,
            ];
        }

        // Pass 2 (order-independent ALTER and INDEX ownership check across the complete CREATE owner map — T02-R1-03 / T02v2-R1-02):
        // First reject any cross-set foreign ALTER or foreign-table INDEX regardless of set planning order.
        foreach ($migrations as $mig) {
            foreach ($mig['alteredTables'] as $table) {
                if (isset($tableOwners[$table]) && $tableOwners[$table] !== $mig['setId']) {
                    throw new SchemaPlanException(
                        'foreign_table_alter',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' alters table '{$table}' owned by '{$tableOwners[$table]}'.",
                        ['migration' => $mig['migration'], 'table' => $table, 'owner' => $tableOwners[$table], 'alteringSet' => $mig['setId']],
                    );
                }
            }
            foreach ($mig['indexes'] as $idxSpec) {
                $idxName = $idxSpec['name'];
                $table = $idxSpec['table'];
                if (isset($tableOwners[$idxName])) {
                    throw new SchemaPlanException(
                        'duplicate_index',
                        "Physical index '{$idxName}' in '{$mig['setId']}' collides with physical table owned by '{$tableOwners[$idxName]}'.",
                        ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'tableOwner' => $tableOwners[$idxName], 'setId' => $mig['setId']],
                    );
                }
                if (isset($tableOwners[$table]) && $tableOwners[$table] !== $mig['setId']) {
                    throw new SchemaPlanException(
                        'foreign_index_target',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' creates index '{$idxName}' on table '{$table}' owned by '{$tableOwners[$table]}'.",
                        ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'owner' => $tableOwners[$table], 'indexingSet' => $mig['setId']],
                    );
                }
            }
        }

        // Verify previously applied migrations from previousCatalog still exist in the plan (two-way upgrade immutability).
        if ($this->policy->previousCatalog !== null) {
            foreach ($this->policy->previousCatalog->appliedMigrationNames() as $prevMig) {
                if (! isset($seenMigrationNames[$prevMig])) {
                    throw new SchemaPlanException(
                        'missing_migration_file',
                        "Previously applied migration '{$prevMig}' from prior release is missing from planned sets.",
                        ['migration' => $prevMig],
                    );
                }
            }
        }

        // Verify table map completeness against expectedCatalog (prevents unmapped physical tables from escaping ownership!).
        if ($this->policy->expectedCatalog !== null) {
            $expectedTables = $this->policy->expectedCatalog->schemaTables();
            $expectedTableLookup = array_fill_keys($expectedTables, true);
            foreach ($expectedTables as $tbl) {
                if (! isset($tableOwners[$tbl])) {
                    throw new SchemaPlanException(
                        'incomplete_table_map',
                        "Expected catalog table '{$tbl}' has no owning migration in schema plan/map.",
                        ['table' => $tbl],
                    );
                }
            }
            foreach ($tableOwners as $tbl => $ownerSet) {
                if (! isset($expectedTableLookup[$tbl])) {
                    throw new SchemaPlanException(
                        'incomplete_table_map',
                        "Planned table '{$tbl}' owned by '{$ownerSet}' is missing from expectedCatalog.",
                        ['table' => $tbl, 'setId' => $ownerSet],
                    );
                }
            }
            foreach ($migrations as $mig) {
                foreach ($mig['indexes'] as $idxSpec) {
                    $tbl = $idxSpec['table'];
                    $idxName = $idxSpec['name'];
                    if (! isset($this->policy->expectedCatalog->indexes[$tbl][$idxName])) {
                        throw new SchemaPlanException(
                            'incomplete_index_map',
                            "Planned index '{$idxName}' on '{$tbl}' owned by '{$mig['setId']}' is missing from expectedCatalog.",
                            ['index' => $idxName, 'table' => $tbl, 'setId' => $mig['setId'], 'migration' => $mig['migration']],
                        );
                    }
                }
            }
        }

        // Clean catalog-delta compatibility validation (previousCatalog -> expectedCatalog) for expansion phase.
        if ($this->policy->previousCatalog !== null && $this->policy->expectedCatalog !== null) {
            $this->validateCatalogCompatibility(
                $this->policy->previousCatalog,
                $this->policy->expectedCatalog,
                $tableOwners,
                $compatibilityIssues,
            );
        }

        // Reject incompatible expansion changes if policy enforces compatible-first-phase only.
        if ($this->policy->enforceCompatibleExpansionOnly && $compatibilityIssues !== []) {
            $first = $compatibilityIssues[0];
            throw new SchemaPlanException(
                'incompatible_schema_change',
                "Incompatible schema change in '{$first['migration']}' ({$first['code']}): {$first['message']}",
                ['issues' => $compatibilityIssues],
            );
        }

        // Pass 2b: reject any ALTER or INDEX targeting an unknown table or a table created later in the same set (without previousCatalog).
        foreach ($migrations as $migIdx => $mig) {
            foreach ($mig['alteredTables'] as $table) {
                $existsInPrev = $this->policy->previousCatalog !== null
                    && isset($this->policy->previousCatalog->relations[$table]);
                if (! isset($tableOwners[$table])) {
                    if (! $existsInPrev) {
                        throw new SchemaPlanException(
                            'unknown_alter_target',
                            "Migration '{$mig['migration']}' in '{$mig['setId']}' alters unknown table '{$table}'.",
                            ['migration' => $mig['migration'], 'table' => $table, 'setId' => $mig['setId']],
                        );
                    }
                } elseif (! $existsInPrev && ($tableCreatedAtIndex[$table] ?? PHP_INT_MAX) > $migIdx) {
                    throw new SchemaPlanException(
                        'unknown_alter_target',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' alters table '{$table}' before its creating migration.",
                        ['migration' => $mig['migration'], 'table' => $table, 'setId' => $mig['setId']],
                    );
                }
            }
            foreach ($mig['indexes'] as $idxSpec) {
                $idxName = $idxSpec['name'];
                $table = $idxSpec['table'];
                $existsInPrev = $this->policy->previousCatalog !== null
                    && isset($this->policy->previousCatalog->relations[$table]);
                if (! isset($tableOwners[$table])) {
                    if (! $existsInPrev) {
                        throw new SchemaPlanException(
                            'unknown_index_target',
                            "Migration '{$mig['migration']}' in '{$mig['setId']}' creates index '{$idxName}' on unknown table '{$table}'.",
                            ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'setId' => $mig['setId']],
                        );
                    }
                } elseif (! $existsInPrev && ($tableCreatedAtIndex[$table] ?? PHP_INT_MAX) > $migIdx) {
                    throw new SchemaPlanException(
                        'unknown_index_target',
                        "Migration '{$mig['migration']}' in '{$mig['setId']}' creates index '{$idxName}' on table '{$table}' before its creating migration.",
                        ['migration' => $mig['migration'], 'index' => $idxName, 'table' => $table, 'setId' => $mig['setId']],
                    );
                }
            }
        }

        $canonical = [
            'releaseId' => $this->policy->releaseId,
            'profile' => $this->policy->profile,
            'connection' => $connection,
            'database' => $this->policy->expectedDatabase,
            'schemaName' => $this->policy->schemaName,
            'groups' => $groups,
            'migrations' => $migrations,
            'prefixOwners' => $prefixOwners,
            'indexOwners' => $indexOwners,
            'expectedCatalog' => $this->policy->expectedCatalog?->catalogDigest,
        ];
        $planDigest = hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return new SchemaPlan(
            releaseId: $this->policy->releaseId,
            profile: $this->policy->profile,
            connection: $connection,
            database: $this->policy->expectedDatabase,
            schemaName: $this->policy->schemaName,
            groups: $groups,
            migrations: $migrations,
            prefixOwners: $prefixOwners,
            tableOwners: $tableOwners,
            compatibilityIssues: $compatibilityIssues,
            planDigest: $planDigest,
            previousCatalog: $this->policy->previousCatalog,
            expectedCatalog: $this->policy->expectedCatalog,
            lockTimeoutMs: $this->policy->lockTimeoutMs,
            statementTimeoutMs: $this->policy->statementTimeoutMs,
            advisoryLockNamespace: $this->policy->advisoryLockNamespace,
            setDirectories: $setDirectories,
            intermediateCatalogs: $this->policy->intermediateCatalogs,
            indexOwners: $indexOwners,
        );
    }

    private function assertAutoLoadDisabled(): void
    {
        if (SchemaMigrationGuard::isEnabled($this->config)) {
            throw new SchemaPlanException(
                'auto_load_enabled',
                'packman.schema.auto_load_migrations must be explicitly set to false before planning or applying schemas.',
                ['configKey' => SchemaMigrationGuard::CONFIG_KEY],
            );
        }

        $loadedPaths = $this->migrator->paths();
        if ($loadedPaths !== []) {
            throw new SchemaPlanException(
                'auto_load_paths_present',
                'Laravel Migrator already contains auto-loaded migration paths; disable provider auto-loading.',
                ['paths' => $loadedPaths],
            );
        }
    }

    /**
     * @param  array<string, string>  $ownerPrefixes  package => prefix (e.g. 'studio/pickup' => 'cst')
     * @return array<string, string>  prefix => package
     */
    private function validateOwnerPrefixes(array $ownerPrefixes): array
    {
        $byPrefix = [];
        foreach ($ownerPrefixes as $owner => $prefix) {
            if (strlen($prefix) < 2 || strlen($prefix) > 3 || ! ctype_lower($prefix)) {
                throw new SchemaPlanException(
                    'invalid_prefix',
                    "Table prefix '{$prefix}' for '{$owner}' must be 2 or 3 lowercase ASCII letters.",
                    ['owner' => $owner, 'prefix' => $prefix],
                );
            }
            if (isset($byPrefix[$prefix]) && $byPrefix[$prefix] !== $owner) {
                throw new SchemaPlanException(
                    'prefix_conflict',
                    "Table prefix '{$prefix}' is claimed by both '{$byPrefix[$prefix]}' and '{$owner}'.",
                    ['prefix' => $prefix, 'first' => $byPrefix[$prefix], 'second' => $owner],
                );
            }
            $byPrefix[$prefix] = $owner;
        }
        ksort($byPrefix, SORT_STRING);

        return $byPrefix;
    }

    private function validateSetBasics(SchemaSet $set, string $connection): void
    {
        if (! in_array('pgsql', $set->drivers, true)) {
            throw new SchemaPlanException(
                'unsupported_driver',
                "SchemaSet '{$set->id()}' does not declare pgsql driver support.",
                ['setId' => $set->id(), 'drivers' => $set->drivers],
            );
        }

        if ($set->scope === SchemaScope::Dedicated) {
            if ($set->connection !== $connection) {
                throw new SchemaPlanException(
                    'connection_mismatch',
                    "Dedicated SchemaSet '{$set->id()}' targets connection '{$set->connection}', not '{$connection}'.",
                    ['setId' => $set->id(), 'expected' => $set->connection, 'actual' => $connection],
                );
            }
        } elseif ($set->connection !== null && $set->connection !== $connection) {
            throw new SchemaPlanException(
                'connection_mismatch',
                "SchemaSet '{$set->id()}' targets connection '{$set->connection}', not '{$connection}'.",
                ['setId' => $set->id(), 'expected' => $set->connection, 'actual' => $connection],
            );
        }

        // Cross-check SchemaSet metadata against release manifest expectedSets when supplied.
        if ($this->policy->expectedSets !== []) {
            $spec = $this->policy->expectedSets[$set->id()] ?? null;
            if (! is_array($spec)) {
                throw new SchemaPlanException(
                    'set_metadata_mismatch',
                    "SchemaSet '{$set->id()}' is missing from release manifest sets metadata.",
                    ['setId' => $set->id()],
                );
            }
            $expectedPrereqs = is_array($spec['prerequisiteSets'] ?? null) ? array_values($spec['prerequisiteSets']) : [];
            $actualPrereqs = array_values($set->prerequisiteSets);
            sort($expectedPrereqs, SORT_STRING);
            sort($actualPrereqs, SORT_STRING);

            if (
                ($spec['package'] ?? null) !== $set->package
                || ($spec['name'] ?? null) !== $set->name
                || ($spec['version'] ?? null) !== $set->version
                || ($spec['scope'] ?? null) !== $set->scope->value
                || ($spec['lifecycle'] ?? null) !== $set->lifecycle->value
                || $expectedPrereqs !== $actualPrereqs
            ) {
                throw new SchemaPlanException(
                    'set_metadata_mismatch',
                    "SchemaSet '{$set->id()}' runtime metadata does not match approved release manifest.",
                    [
                        'setId' => $set->id(),
                        'expected' => [
                            'package' => $spec['package'] ?? null,
                            'name' => $spec['name'] ?? null,
                            'version' => $spec['version'] ?? null,
                            'scope' => $spec['scope'] ?? null,
                            'lifecycle' => $spec['lifecycle'] ?? null,
                            'prerequisiteSets' => $expectedPrereqs,
                        ],
                        'actual' => [
                            'package' => $set->package,
                            'name' => $set->name,
                            'version' => $set->version,
                            'scope' => $set->scope->value,
                            'lifecycle' => $set->lifecycle->value,
                            'prerequisiteSets' => $actualPrereqs,
                        ],
                    ],
                );
            }
        }

        $realDir = realpath($set->path);
        if ($realDir === false || ! is_dir($realDir)) {
            throw new SchemaPlanException(
                'untrusted_path',
                "SchemaSet '{$set->id()}' migration path '{$set->path}' does not resolve to an existing directory.",
                ['setId' => $set->id(), 'path' => $set->path],
            );
        }

        if (isset($this->policy->trustedRoots[$set->package])) {
            $trustedRoot = realpath($this->policy->trustedRoots[$set->package]);
            if ($trustedRoot === false || ($realDir !== $trustedRoot && ! str_starts_with($realDir, $trustedRoot.DIRECTORY_SEPARATOR))) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "SchemaSet '{$set->id()}' resolved directory '{$realDir}' escapes trusted package root '{$trustedRoot}'.",
                    ['setId' => $set->id(), 'realDir' => $realDir, 'trustedRoot' => $trustedRoot],
                );
            }
        } elseif ($this->policy->trustedRoots !== []) {
            throw new SchemaPlanException(
                'unknown_owner',
                "SchemaSet '{$set->id()}' package '{$set->package}' has no trusted root in release manifest.",
                ['setId' => $set->id(), 'owner' => $set->package],
            );
        }
    }

    /**
     * @param  array<string, true>  $allowedLookup
     * @param  array<string, SchemaSet>  $resolved
     * @param  array<string, int>  $levels
     * @param  array<string, true>  $visiting
     */
    private function resolveDependencies(
        SchemaSet $set,
        string $connection,
        array $allowedLookup,
        array &$resolved,
        array &$levels,
        array &$visiting,
    ): int {
        $id = $set->id();
        if (isset($levels[$id])) {
            return $levels[$id];
        }
        if (isset($visiting[$id])) {
            throw new SchemaPlanException(
                'prerequisite_cycle',
                'Cyclic SchemaSet prerequisite chain: '.implode(' -> ', [...array_keys($visiting), $id]),
                ['cycle' => [...array_keys($visiting), $id]],
            );
        }

        $visiting[$id] = true;
        $deps = $set->prerequisiteSets;
        if (
            $set->lifecycle === SchemaLifecycle::Module
            && $set->scope === SchemaScope::Tenant
            && $this->modulePrerequisiteSetId !== null
            && $this->modulePrerequisiteSetId !== $id
            && ! in_array($this->modulePrerequisiteSetId, $deps, true)
        ) {
            $deps[] = $this->modulePrerequisiteSetId;
        }

        $level = 0;
        foreach ($deps as $depId) {
            if (! isset($allowedLookup[$depId])) {
                throw new SchemaPlanException(
                    'disallowed_set',
                    "Prerequisite SchemaSet '{$depId}' required by '{$id}' is not permitted in profile '{$this->policy->profile}'.",
                    ['setId' => $id, 'prerequisite' => $depId],
                );
            }
            try {
                $dep = $this->sets->get($depId);
            } catch (SchemaSetException $e) {
                throw new SchemaPlanException(
                    'missing_prerequisite',
                    "Prerequisite SchemaSet '{$depId}' required by '{$id}' is missing.",
                    ['setId' => $id, 'prerequisite' => $depId],
                    $e,
                );
            }

            if ($dep->scope !== $set->scope || $dep->connection !== $set->connection) {
                throw new SchemaPlanException(
                    'invalid_prerequisite',
                    "Prerequisite '{$depId}' of '{$id}' belongs to a different scope or connection.",
                    ['setId' => $id, 'prerequisite' => $depId],
                );
            }

            if ($set->lifecycle === SchemaLifecycle::Platform && $dep->lifecycle === SchemaLifecycle::Module) {
                throw new SchemaPlanException(
                    'platform_depends_on_module',
                    "Platform SchemaSet '{$id}' cannot depend on Module SchemaSet '{$depId}'.",
                    ['setId' => $id, 'prerequisite' => $depId],
                );
            }

            $this->validateSetBasics($dep, $connection);
            $resolved[$dep->id()] = $dep;
            $level = max($level, 1 + $this->resolveDependencies($dep, $connection, $allowedLookup, $resolved, $levels, $visiting));
        }

        unset($visiting[$id]);

        return $levels[$id] = $level;
    }

    /**
     * @param  array<string, string>  $prefixOwners
     * @param  array<string, string>  $seenMigrationNames
     * @param  array<string, string>  $tableOwners
     * @param  array<string, string>  $indexOwners
     * @param  array<string, int>  $tableCreatedAtIndex
     * @param  list<array<string, mixed>>  $migrations
     * @param  list<array{migration: string, setId: string, code: string, message: string, detail?: string}>  $compatibilityIssues
     */
    private function inspectSetMigrations(
        SchemaSet $set,
        string $connection,
        array $prefixOwners,
        array &$seenMigrationNames,
        array &$tableOwners,
        array &$indexOwners,
        array &$tableCreatedAtIndex,
        array &$migrations,
        array &$compatibilityIssues,
    ): void {
        $realDir = realpath($set->path);
        assert(is_string($realDir));
        $files = glob($realDir.'/*.php');
        if ($files === false) {
            $files = [];
        }
        sort($files, SORT_STRING);

        $trustedRoot = isset($this->policy->trustedRoots[$set->package])
            ? realpath($this->policy->trustedRoots[$set->package])
            : null;

        // Index expected migrations for this set (two-way check when expectedSets is supplied).
        /** @var array<string, array<string, mixed>> $expectedMigrations */
        $expectedMigrations = [];
        $hasExpectedSetSpec = isset($this->policy->expectedSets[$set->id()]['migrations'])
            && is_array($this->policy->expectedSets[$set->id()]['migrations']);
        if ($hasExpectedSetSpec) {
            foreach ($this->policy->expectedSets[$set->id()]['migrations'] as $em) {
                if (is_array($em) && isset($em['migration']) && is_string($em['migration'])) {
                    $expectedMigrations[$em['migration']] = $em;
                }
            }
        }

        $actualNamesInSet = [];

        foreach ($files as $file) {
            if (is_link($file)) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "Migration file '{$file}' in '{$set->id()}' must not be a symlink.",
                    ['setId' => $set->id(), 'file' => $file],
                );
            }
            $realFile = realpath($file);
            if ($realFile === false || ($trustedRoot !== null && $trustedRoot !== false && ! str_starts_with($realFile, $trustedRoot.DIRECTORY_SEPARATOR))) {
                throw new SchemaPlanException(
                    'untrusted_path',
                    "Migration file '{$file}' in '{$set->id()}' escapes trusted root.",
                    ['setId' => $set->id(), 'file' => $file],
                );
            }

            $name = basename($realFile, '.php');
            $actualNamesInSet[$name] = true;

            // Two-way check (part 1): reject extra/unlisted migration file when expectedSets is enforced.
            if ($hasExpectedSetSpec && ! isset($expectedMigrations[$name])) {
                throw new SchemaPlanException(
                    'unexpected_migration_file',
                    "Unexpected migration file '{$name}' found in '{$set->id()}' directory '{$realDir}'.",
                    ['setId' => $set->id(), 'migration' => $name, 'path' => $realFile],
                );
            }

            // Cross-scope uniqueness on the same physical connection (Central + Tenant share one `migrations` table!)
            if (isset($seenMigrationNames[$name])) {
                throw new SchemaPlanException(
                    'duplicate_migration_name',
                    "Migration filename '{$name}' appears in both '{$seenMigrationNames[$name]}' and '{$set->id()}' on connection '{$connection}'.",
                    ['migration' => $name, 'first' => $seenMigrationNames[$name], 'second' => $set->id()],
                );
            }
            $seenMigrationNames[$name] = $set->id();

            $sha256 = hash_file('sha256', $realFile);
            if ($sha256 === false) {
                throw new SchemaPlanException('unreadable_migration', "Unable to hash migration '{$realFile}'.");
            }

            // Verify against expectedSets manifest hash when present.
            $manifestEntry = $expectedMigrations[$name] ?? null;
            $manifestHashVerified = false;
            if ($manifestEntry !== null && isset($manifestEntry['sha256']) && is_string($manifestEntry['sha256'])) {
                if (! hash_equals($manifestEntry['sha256'], $sha256)) {
                    throw new SchemaPlanException(
                        'migration_hash_mismatch',
                        "Migration '{$name}' in '{$set->id()}' does not match release manifest SHA-256: expected '{$manifestEntry['sha256']}', got '{$sha256}'.",
                        ['migration' => $name, 'setId' => $set->id(), 'expected' => $manifestEntry['sha256'], 'actual' => $sha256],
                    );
                }
                $manifestHashVerified = true;
            }

            // Frozen applied migration hash check
            if (isset($this->policy->frozenMigrationHashes[$name]) && ! hash_equals($this->policy->frozenMigrationHashes[$name], $sha256)) {
                throw new SchemaPlanException(
                    'migration_hash_mismatch',
                    "Applied migration '{$name}' bytes changed: expected SHA-256 '{$this->policy->frozenMigrationHashes[$name]}', got '{$sha256}'.",
                    [
                        'migration' => $name,
                        'expected' => $this->policy->frozenMigrationHashes[$name],
                        'actual' => $sha256,
                    ],
                );
            }

            $analysis = $this->analyzer->analyzeFile($realFile);

            // Approved compatibility overrides ONLY apply when exact SHA-256 matched the verified release manifest.
            /** @var list<string> $approvedCompatibility */
            $approvedCompatibility = ($manifestHashVerified && is_array($manifestEntry['approvedCompatibility'] ?? null))
                ? array_values($manifestEntry['approvedCompatibility'])
                : [];

            // Reject unrecognized dynamic/delegated DDL effects unless explicitly inventoried with verified SHA-256 in release manifest.
            if ($analysis['unrecognizedEffects'] !== [] && ! $manifestHashVerified) {
                throw new SchemaPlanException(
                    'unconfirmed_ddl_effect',
                    "Migration '{$name}' in '{$set->id()}' contains unrecognized or delegated DDL (".implode(', ', $analysis['unrecognizedEffects']).') without a verified release manifest entry.',
                    ['migration' => $name, 'setId' => $set->id(), 'effects' => $analysis['unrecognizedEffects']],
                );
            }

            // Hard-block non-transactional / CONCURRENTLY / unsupported index / explicit tx / wrong connection immediately
            foreach ($analysis['issues'] as $issue) {
                $code = $issue['code'];
                if (in_array($code, [
                    'concurrent_index_forbidden',
                    'unsupported_index_type',
                    'non_transactional_migration',
                    'explicit_transaction_control',
                    'connection_mismatch',
                    'unreadable_migration',
                ], true)) {
                    throw new SchemaPlanException(
                        $code,
                        "Migration '{$name}' in '{$set->id()}': {$issue['message']}",
                        ['migration' => $name, 'setId' => $set->id(), 'detail' => $issue['detail'] ?? null],
                    );
                }

                if (in_array($code, $approvedCompatibility, true)) {
                    continue;
                }

                $compatibilityIssues[] = [
                    'migration' => $name,
                    'setId' => $set->id(),
                    'code' => $code,
                    'message' => $issue['message'],
                    'detail' => $issue['detail'] ?? '',
                ];
            }

            if ($analysis['declaredConnection'] !== null && $analysis['declaredConnection'] !== $connection) {
                throw new SchemaPlanException(
                    'connection_mismatch',
                    "Migration '{$name}' hardcodes getConnection() = '{$analysis['declaredConnection']}', expected '{$connection}'.",
                    ['migration' => $name, 'declared' => $analysis['declaredConnection'], 'expected' => $connection],
                );
            }

            // Resolve physical table names after configured package prefixes, merging verified manifest tables for delegated installers.
            $rawCreated = [];
            foreach ($analysis['createdTables'] as $logical) {
                $rawCreated[] = $this->resolvePhysicalTableName($logical, $analysis['extendsClass'], $analysis['hasTablesFalse']);
            }
            if ($manifestHashVerified && is_array($manifestEntry['tables'] ?? null)) {
                foreach ($manifestEntry['tables'] as $manifestTable) {
                    if (is_string($manifestTable) && ! in_array($manifestTable, $rawCreated, true)) {
                        $rawCreated[] = $manifestTable;
                    }
                }
            }

            $physicalCreated = [];
            $nextMigrationIndex = count($migrations);
            foreach ($rawCreated as $table) {
                $this->assertPhysicalTableAllowed($table, $set, $name, $prefixOwners);
                // Reject duplicate physical table creation across sets, within a set, AND within a single file (T02-R1-03).
                if (isset($tableOwners[$table])) {
                    throw new SchemaPlanException(
                        'duplicate_table',
                        "Physical table '{$table}' is created more than once (first by '{$tableOwners[$table]}', again by '{$set->id()}' in '{$name}').",
                        ['table' => $table, 'first' => $tableOwners[$table], 'second' => $set->id(), 'migration' => $name],
                    );
                }
                $tableOwners[$table] = $set->id();
                $tableCreatedAtIndex[$table] = $nextMigrationIndex;
                $physicalCreated[] = $table;
            }

            $rawAltered = [];
            foreach ($analysis['alteredTables'] as $logical) {
                $tbl = $this->resolvePhysicalTableName($logical, $analysis['extendsClass'], $analysis['hasTablesFalse']);
                if (! in_array($tbl, $physicalCreated, true) && ! in_array($tbl, $rawAltered, true)) {
                    $rawAltered[] = $tbl;
                }
            }
            if ($manifestHashVerified && is_array($manifestEntry['alteredTables'] ?? null)) {
                foreach ($manifestEntry['alteredTables'] as $manifestAltered) {
                    if (is_string($manifestAltered) && ! in_array($manifestAltered, $physicalCreated, true) && ! in_array($manifestAltered, $rawAltered, true)) {
                        $rawAltered[] = $manifestAltered;
                    }
                }
            }

            // Prefix validation runs in Pass 1; cross-set and unknown ALTER ownership checks run in Pass 2 over the complete owner map.
            $physicalAltered = [];
            foreach ($rawAltered as $table) {
                $this->assertPhysicalTableAllowed($table, $set, $name, $prefixOwners);
                $physicalAltered[] = $table;
            }

            // Resolve physical SQL index creations (T02v2-R1-02): validate identifier length, target table prefix, and collisions before DDL.
            $rawIndexes = [];
            $seenIndexPairs = [];
            foreach ($analysis['createdIndexes'] as $idxEntry) {
                $rawTbl = (string) $idxEntry['table'];
                $idxName = (string) $idxEntry['name'];
                $tbl = $this->resolvePhysicalTableName($rawTbl, $analysis['extendsClass'], $analysis['hasTablesFalse']);
                if ($tbl !== $rawTbl && str_starts_with($idxName, $rawTbl.'_')) {
                    $idxName = $this->resolvePhysicalTableName($idxName, $analysis['extendsClass'], $analysis['hasTablesFalse']);
                }
                $rawIndexes[] = ['name' => $idxName, 'table' => $tbl];
                $seenIndexPairs[$idxName."\0".$tbl] = true;
            }
            if ($manifestHashVerified && is_array($manifestEntry['indexes'] ?? null)) {
                foreach ($manifestEntry['indexes'] as $manifestIdx) {
                    if (
                        is_array($manifestIdx)
                        && is_string($manifestIdx['name'] ?? null)
                        && is_string($manifestIdx['table'] ?? null)
                    ) {
                        $pairKey = $manifestIdx['name']."\0".$manifestIdx['table'];
                        if (! isset($seenIndexPairs[$pairKey])) {
                            $rawIndexes[] = ['name' => $manifestIdx['name'], 'table' => $manifestIdx['table']];
                            $seenIndexPairs[$pairKey] = true;
                        }
                    }
                }
            }

            $physicalIndexes = [];
            foreach ($rawIndexes as $idxEntry) {
                $idxName = $idxEntry['name'];
                $tbl = $idxEntry['table'];
                if (strlen($idxName) > ConstraintNames::MAX_IDENTIFIER) {
                    throw new SchemaPlanException(
                        'identifier_too_long',
                        "Physical index '{$idxName}' in '{$name}' exceeds PostgreSQL 63-byte identifier limit.",
                        ['index' => $idxName, 'table' => $tbl, 'length' => strlen($idxName)],
                    );
                }
                $this->assertPhysicalTableAllowed($tbl, $set, $name, $prefixOwners);
                if (isset($indexOwners[$idxName])) {
                    throw new SchemaPlanException(
                        'duplicate_index',
                        "Physical index '{$idxName}' is created more than once (first by '{$indexOwners[$idxName]}', again by '{$set->id()}' in '{$name}').",
                        ['index' => $idxName, 'table' => $tbl, 'first' => $indexOwners[$idxName], 'second' => $set->id(), 'migration' => $name],
                    );
                }
                $indexOwners[$idxName] = $set->id();
                $physicalIndexes[] = [
                    'name' => $idxName,
                    'table' => $tbl,
                    'owner' => $set->package,
                ];
            }

            $migrations[] = [
                'connection' => $connection,
                'scope' => $set->scope->value,
                'lifecycle' => $set->lifecycle->value,
                'setId' => $set->id(),
                'setVersion' => $set->version,
                'owner' => $set->package,
                'requiresSets' => $set->prerequisiteSets,
                'migration' => $name,
                'path' => $realFile,
                'sha256' => $sha256,
                'tables' => $physicalCreated,
                'alteredTables' => $physicalAltered,
                'indexes' => $physicalIndexes,
                'hasTablesFalse' => $analysis['hasTablesFalse'],
            ];
        }

        // Two-way check (part 2): reject any expected migration missing from disk!
        if ($hasExpectedSetSpec) {
            foreach ($expectedMigrations as $expectedName => $_meta) {
                if (! isset($actualNamesInSet[$expectedName])) {
                    throw new SchemaPlanException(
                        'missing_migration_file',
                        "Expected migration file '{$expectedName}' is missing from '{$set->id()}' directory '{$realDir}'.",
                        ['setId' => $set->id(), 'migration' => $expectedName, 'directory' => $realDir],
                    );
                }
            }
        }
    }

    /**
     * Verifies clean catalog delta (previousCatalog -> expectedCatalog) satisfies expansion-phase compatibility.
     *
     * @param  array<string, string>  $tableOwners
     * @param  list<array{migration: string, setId: string, code: string, message: string, detail?: string}>  $compatibilityIssues
     */
    private function validateCatalogCompatibility(
        SchemaCatalogSnapshot $previous,
        SchemaCatalogSnapshot $expected,
        array $tableOwners,
        array &$compatibilityIssues,
    ): void {
        foreach ($previous->relations as $rel => $prevMeta) {
            if ($rel === 'migrations') {
                continue;
            }
            if (! isset($expected->relations[$rel])) {
                $compatibilityIssues[] = [
                    'migration' => 'catalog_delta',
                    'setId' => $tableOwners[$rel] ?? 'unknown',
                    'code' => 'incompatible_drop',
                    'message' => "Relation '{$rel}' from previous release is missing in target catalog.",
                    'detail' => $rel,
                ];
            }
        }

        foreach ($previous->columns as $table => $prevCols) {
            if ($table === 'migrations' || ! isset($expected->columns[$table])) {
                continue;
            }
            $expCols = $expected->columns[$table];
            $expByName = [];
            foreach ($expCols as $pos => $col) {
                $expByName[$col['attname']] = ['pos' => $pos, 'col' => $col];
            }
            $prevNames = [];
            foreach ($prevCols as $pos => $prevCol) {
                $colName = (string) $prevCol['attname'];
                $prevNames[$colName] = true;
                if (! isset($expByName[$colName])) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_drop',
                        'message' => "Column '{$table}.{$colName}' from previous release was dropped in target catalog.",
                        'detail' => "{$table}.{$colName}",
                    ];
                    continue;
                }
                $expEntry = $expByName[$colName];
                $expCol = $expEntry['col'];
                if ($expEntry['pos'] !== $pos) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_column_order',
                        'message' => "Column '{$table}.{$colName}' changed position from {$pos} to {$expEntry['pos']}.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
                if (($prevCol['attnotnull'] ?? false) === false && ($expCol['attnotnull'] ?? false) === true) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_not_null',
                        'message' => "Existing nullable column '{$table}.{$colName}' became NOT NULL in target catalog.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
                $prevType = (string) ($prevCol['data_type'] ?? '');
                $expType = (string) ($expCol['data_type'] ?? '');
                if ($prevType !== $expType && ! $this->isSafeTypeWidening($prevType, $expType)) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_type_change',
                        'message' => "Column '{$table}.{$colName}' changed type incompatibly from '{$prevType}' to '{$expType}'.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
            }

            // Newly added columns on existing tables must be nullable or carry a default expression.
            foreach ($expCols as $expCol) {
                $colName = (string) $expCol['attname'];
                if (! isset($prevNames[$colName]) && ($expCol['attnotnull'] ?? false) === true && ($expCol['default_expression'] ?? null) === null) {
                    $compatibilityIssues[] = [
                        'migration' => 'catalog_delta',
                        'setId' => $tableOwners[$table] ?? 'unknown',
                        'code' => 'incompatible_not_null',
                        'message' => "New column '{$table}.{$colName}' on existing table is NOT NULL without DEFAULT.",
                        'detail' => "{$table}.{$colName}",
                    ];
                }
            }
        }
    }

    private function isSafeTypeWidening(string $from, string $to): bool
    {
        if ($from === 'smallint' && in_array($to, ['integer', 'bigint'], true)) {
            return true;
        }
        if ($from === 'integer' && $to === 'bigint') {
            return true;
        }
        if (str_starts_with($from, 'numeric(') && $to === 'numeric') {
            return true;
        }
        if (str_starts_with($from, 'character varying(') && $to === 'text') {
            return true;
        }
        if (str_starts_with($from, 'character varying(') && str_starts_with($to, 'character varying(')) {
            $fromLen = (int) substr($from, strlen('character varying('), -1);
            $toLen = (int) substr($to, strlen('character varying('), -1);

            return $fromLen > 0 && $toLen >= $fromLen;
        }

        return false;
    }

    private function resolvePhysicalTableName(string $logical, ?string $extendsClass, bool $hasTablesFalse): string
    {
        if ($extendsClass !== null && function_exists('app')) {
            try {
                foreach (app()->tagged(\FlexCMS\Delivery\Schema\Contracts\VendorMigrationResolver::class) as $resolver) {
                    if ($resolver instanceof \FlexCMS\Delivery\Schema\Contracts\VendorMigrationResolver && $resolver->supports($extendsClass)) {
                        return $resolver->resolveTableName($logical, $this->config, $hasTablesFalse);
                    }
                }
            } catch (\Throwable) {
                // Fall through to core vendor resolvers when container tag is unavailable.
            }
        }
        if ($extendsClass === 'VaulterMigration') {
            $prefix = (string) $this->config->get('vaulter.database.table_prefix', 'v_');

            return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
        }
        if ($extendsClass === 'PackmanMigration' && ! $hasTablesFalse) {
            $prefix = (string) $this->config->get('packman.schema.table_prefix', 'pmn_');

            return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
        }

        return $logical;
    }

    /** @param array<string, string> $prefixOwners prefix => owner package */
    private function assertPhysicalTableAllowed(string $table, SchemaSet $set, string $migration, array $prefixOwners): void
    {
        if (strlen($table) > ConstraintNames::MAX_IDENTIFIER) {
            throw new SchemaPlanException(
                'identifier_too_long',
                "Physical table '{$table}' in '{$migration}' exceeds PostgreSQL 63-byte identifier limit.",
                ['table' => $table, 'length' => strlen($table)],
            );
        }

        // Check foreign prefix ownership: if table starts with "<prefix>_" owned by another package, reject!
        $underscorePos = strpos($table, '_');
        if ($underscorePos !== false && $underscorePos >= 2 && $underscorePos <= 3) {
            $tablePrefix = substr($table, 0, $underscorePos);
            if (isset($prefixOwners[$tablePrefix]) && $prefixOwners[$tablePrefix] !== $set->package) {
                throw new SchemaPlanException(
                    'foreign_prefix',
                    "Migration '{$migration}' owned by '{$set->package}' touches table '{$table}' with foreign prefix '{$tablePrefix}_' owned by '{$prefixOwners[$tablePrefix]}'.",
                    [
                        'migration' => $migration,
                        'table' => $table,
                        'owner' => $set->package,
                        'prefixOwner' => $prefixOwners[$tablePrefix],
                    ],
                );
            }
        }

        // If this package has an explicit allowed table prefix list, enforce it!
        if (isset($this->policy->packageTablePrefixes[$set->package])) {
            $allowedPrefixes = $this->policy->packageTablePrefixes[$set->package];
            $matched = false;
            foreach ($allowedPrefixes as $allowedPrefix) {
                if (str_starts_with($table, $allowedPrefix)) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                throw new SchemaPlanException(
                    'foreign_prefix',
                    "Migration '{$migration}' owned by '{$set->package}' touches table '{$table}' outside its allowed prefixes [".implode(', ', $allowedPrefixes).'].',
                    ['migration' => $migration, 'table' => $table, 'owner' => $set->package, 'allowed' => $allowedPrefixes],
                );
            }
        }
    }
}
