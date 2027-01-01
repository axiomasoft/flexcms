<?php

declare(strict_types=1);

namespace Flex\Schema\Execution;

use Flex\Schema\Analysis\MigrationInspector;
use Flex\Schema\Analysis\MigrationStaticAnalyzer;
use Flex\Schema\Analysis\MigrationTableNames;
use Flex\Schema\Analysis\PlanIndexValidator;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Introspection\CatalogDeltaValidator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Migrations\Migrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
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
    /** @var list<string> */
    public const array CANONICAL_BUCKET_ORDER = [
        'dedicated:platform',
        'dedicated:module',
        'central:platform',
        'central:module',
        'tenant:platform',
        'tenant:module',
    ];

    public function __construct(
        private SchemaSets $sets,
        private Repository $config,
        private Migrator $migrator,
        private SchemaPolicy $policy,
        private MigrationTableNames $tables,
        private MigrationStaticAnalyzer $analyzer = new MigrationStaticAnalyzer,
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

        $indexValidator = new PlanIndexValidator;
        $prefixOwners = $indexValidator->validateOwnerPrefixes($this->policy->ownerPrefixes);
        $allowedLookup = array_fill_keys($this->policy->allowedSetIds, true);
        $resolved = $this->resolveRequestedSets($setIds, $connection, $allowedLookup, $indexValidator);

        $levels = [];
        $visiting = [];
        foreach (array_values($resolved) as $set) {
            $this->resolveDependencies($set, $connection, $allowedLookup, $indexValidator, $resolved, $levels, $visiting);
        }

        foreach ($resolved as $set) {
            if ($set->lifecycle === SchemaLifecycle::Module && ! $this->moduleBoundaryAvailable) {
                throw new SchemaPlanException(
                    'boundary_order_error',
                    "Module SchemaSet '{$set->id()}' requires ModuleMigrationBoundary to be registered before SchemaMigrator is resolved.",
                    ['setId' => $set->id()],
                );
            }
        }

        $inspector = new MigrationInspector($this->tables, $this->policy, $this->analyzer);
        $deltaValidator = new CatalogDeltaValidator;

        $buckets = [];
        foreach ($resolved as $set) {
            $buckets[$set->scope->value.':'.$set->lifecycle->value][$set->id()] = $set;
        }

        $unknownBuckets = array_values(array_diff(array_keys($buckets), self::CANONICAL_BUCKET_ORDER));
        if ($unknownBuckets !== []) {
            throw new SchemaPlanException(
                'unsupported_scope_lifecycle',
                'Unsupported schema scope/lifecycle bucket(s): '.implode(', ', $unknownBuckets),
                ['buckets' => $unknownBuckets],
            );
        }

        $groups = [];
        $migrations = [];
        $seenMigrationNames = [];
        $tableOwners = [];
        $indexOwners = [];
        $tableCreatedAtIndex = [];
        $setDirectories = [];
        $compatibilityIssues = [];

        foreach (self::CANONICAL_BUCKET_ORDER as $bucketKey) {
            if (! isset($buckets[$bucketKey])) {
                continue;
            }
            $bucketSets = $buckets[$bucketKey];
            $byLevel = [];
            foreach ($bucketSets as $id => $set) {
                $byLevel[$levels[$id] ?? 0][$id] = $set;
            }
            ksort($byLevel, SORT_NUMERIC);

            $batches = [];
            $orderedSetIds = [];
            $firstSet = reset($bucketSets);

            foreach ($byLevel as $levelSets) {
                ksort($levelSets, SORT_STRING);
                $batches[] = array_keys($levelSets);
                foreach ($levelSets as $set) {
                    $orderedSetIds[] = $set->id();
                    $realDir = realpath($set->path);
                    assert(is_string($realDir));
                    $setDirectories[$set->id()] = $realDir;
                    $inspector->inspectSet(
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

        $indexValidator->assertOwnership($migrations, $tableOwners);

        if ($this->policy->previousCatalog instanceof SchemaCatalogSnapshot) {
            $deltaValidator->assertPreviousMigrationsExist($this->policy->previousCatalog, $seenMigrationNames);
        }

        if ($this->policy->expectedCatalog instanceof SchemaCatalogSnapshot) {
            $deltaValidator->assertMapCompleteness($this->policy->expectedCatalog, $tableOwners, $migrations);
        }

        if ($this->policy->previousCatalog instanceof SchemaCatalogSnapshot && $this->policy->expectedCatalog instanceof SchemaCatalogSnapshot) {
            $deltaValidator->validateCompatibility(
                $this->policy->previousCatalog,
                $this->policy->expectedCatalog,
                $tableOwners,
                $compatibilityIssues,
            );
        }

        if ($this->policy->enforceCompatibleExpansionOnly && $compatibilityIssues !== []) {
            $first = $compatibilityIssues[0];
            throw new SchemaPlanException(
                'incompatible_schema_change',
                "Incompatible schema change in '{$first['migration']}' ({$first['code']}): {$first['message']}",
                ['issues' => $compatibilityIssues],
            );
        }

        $indexValidator->assertTargetOrdering($migrations, $tableOwners, $tableCreatedAtIndex, $this->policy->previousCatalog);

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

        /** @var list<array{
         *     connection: string,
         *     scope: string,
         *     lifecycle: string,
         *     setId: string,
         *     setVersion: int,
         *     owner: string,
         *     requiresSets: list<string>,
         *     migration: string,
         *     path: string,
         *     sha256: string,
         *     tables: list<string>,
         *     alteredTables: list<string>,
         *     indexes: list<array{name: string, table: string, owner: string}>,
         *     hasTablesFalse: bool
         * }> $migrations */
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

    /**
     * @param  list<string>  $setIds
     * @param  array<string, true>  $allowedLookup
     * @return array<string, SchemaSet>
     */
    private function resolveRequestedSets(array $setIds, string $connection, array $allowedLookup, PlanIndexValidator $validator): array
    {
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
            $validator->validateSetBasics($set, $connection, $this->policy);
            $resolved[$set->id()] = $set;
        }

        return $resolved;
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
     * @param  array<string, true>  $allowedLookup
     * @param  array<string, SchemaSet>  $resolved
     * @param  array<string, int>  $levels
     * @param  array<string, true>  $visiting
     */
    private function resolveDependencies(
        SchemaSet $set,
        string $connection,
        array $allowedLookup,
        PlanIndexValidator $validator,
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

            $validator->validateSetBasics($dep, $connection, $this->policy);
            $resolved[$dep->id()] = $dep;
            $level = max($level, 1 + $this->resolveDependencies($dep, $connection, $allowedLookup, $validator, $resolved, $levels, $visiting));
        }

        unset($visiting[$id]);

        return $levels[$id] = $level;
    }
}
