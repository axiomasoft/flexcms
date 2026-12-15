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

        // Resolve requested sets and validate allowlist + connection + driver.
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
                    $this->inspectSetMigrations(
                        $set,
                        $connection,
                        $prefixOwners,
                        $seenMigrationNames,
                        $tableOwners,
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

        // Reject incompatible expansion changes if policy enforces compatible-first-phase only.
        if ($this->policy->enforceCompatibleExpansionOnly && $compatibilityIssues !== []) {
            $first = $compatibilityIssues[0];
            throw new SchemaPlanException(
                'incompatible_schema_change',
                "Incompatible schema change in '{$first['migration']}' ({$first['code']}): {$first['message']}",
                ['issues' => $compatibilityIssues],
            );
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
     * @param  list<array<string, mixed>>  $migrations
     * @param  list<array{migration: string, setId: string, code: string, message: string, detail?: string}>  $compatibilityIssues
     */
    private function inspectSetMigrations(
        SchemaSet $set,
        string $connection,
        array $prefixOwners,
        array &$seenMigrationNames,
        array &$tableOwners,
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

            // Resolve physical table names after configured package prefixes (e.g. CommerzMigration -> cmz_, VaulterMigration -> v_),
            // preserving literal physical names for hasTables()===false (e.g. med_files, dlv_*, cst_*).
            $physicalCreated = [];
            foreach ($analysis['createdTables'] as $logical) {
                $table = $this->resolvePhysicalTableName($logical, $analysis['extendsClass'], $analysis['hasTablesFalse']);
                $this->assertPhysicalTableAllowed($table, $set, $name, $prefixOwners);
                if (isset($tableOwners[$table]) && $tableOwners[$table] !== $set->id()) {
                    throw new SchemaPlanException(
                        'duplicate_table',
                        "Physical table '{$table}' is created by both '{$tableOwners[$table]}' and '{$set->id()}'.",
                        ['table' => $table, 'first' => $tableOwners[$table], 'second' => $set->id()],
                    );
                }
                $tableOwners[$table] = $set->id();
                $physicalCreated[] = $table;
            }

            $physicalAltered = [];
            foreach ($analysis['alteredTables'] as $logical) {
                $table = $this->resolvePhysicalTableName($logical, $analysis['extendsClass'], $analysis['hasTablesFalse']);
                $this->assertPhysicalTableAllowed($table, $set, $name, $prefixOwners);
                $physicalAltered[] = $table;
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
                'hasTablesFalse' => $analysis['hasTablesFalse'],
            ];
        }
    }

    private function resolvePhysicalTableName(string $logical, ?string $extendsClass, bool $hasTablesFalse): string
    {
        if ($extendsClass === 'CommerzMigration') {
            $prefix = (string) $this->config->get('commerz.table_prefix', 'cmz_');

            return str_starts_with($logical, $prefix) ? $logical : $prefix.$logical;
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
