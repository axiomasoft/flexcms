<?php

declare(strict_types=1);

namespace Flex\Bench;

use Flex\Schema\Data\ModuleOwnership;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaDiff;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Enums\ModuleJournal;
use Flex\Schema\Execution\CompareSchema;
use Flex\Schema\Introspection\CatalogSnapshotDiffer;
use Packman\Schema\Enums\SchemaLifecycle;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use ReflectionClass;
use UnexpectedValueException;

#[BeforeMethods('setUp')]
final class SchemaDiffBench
{
    private ?CompareSchema $comparator = null;

    private ?SchemaCatalogSnapshot $expected = null;

    private ?SchemaCatalogSnapshot $drifted = null;

    private ?SchemaPlan $plan = null;

    /** @var array<string, SchemaCatalogSnapshot> */
    private array $moduleDeltas = [];

    private ?SchemaDiff $diff = null;

    private ?SchemaCatalogSnapshot $composed = null;

    public function setUp(): void
    {
        $comparator = (new ReflectionClass(CompareSchema::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CompareSchema::class, 'differ'))->setValue($comparator, new CatalogSnapshotDiffer);
        $this->comparator = $comparator;

        $baseData = $this->buildCatalogArray(tableCount: 18);
        $this->expected = SchemaCatalogSnapshot::fromNormalizedArray($baseData, 'app', 'flexcms', 'public');

        $driftedData = $baseData;
        $driftedData['columns']['cms_pages'][1]['data_type'] = 'character varying(512)';
        $driftedData['indexes']['cms_pages']['idx_cms_pages_extra'] = [
            'indisprimary' => false,
            'indisunique' => false,
            'indnullsnotdistinct' => false,
            'indisready' => true,
            'indisvalid' => true,
            'definition' => 'CREATE INDEX idx_cms_pages_extra ON public.cms_pages USING btree (slug)',
            'predicate' => null,
        ];
        unset($driftedData['constraints']['cms_pages']['chk_cms_pages_slug']);
        $driftedData['relations']['cms_revisions']['role_name'] = 'legacy_owner';
        $this->drifted = SchemaCatalogSnapshot::fromNormalizedArray($driftedData, 'app', 'flexcms', 'public');

        /** @var array<string, string> $tableOwners */
        $tableOwners = [];
        $migrations = [];
        foreach (array_keys($baseData['relations']) as $idx => $rawTable) {
            $table = (string) $rawTable;
            $tableOwners[$table] = 'flexcms/core';
            $migrations[] = [
                'connection' => 'app',
                'scope' => ModuleJournal::Central->value,
                'lifecycle' => SchemaLifecycle::Platform->value,
                'setId' => 'flexcms/core',
                'setVersion' => 1,
                'owner' => 'flexcms/core',
                'requiresSets' => [],
                'migration' => sprintf('2026_12_15_%06d_create_%s', $idx + 1, $table),
                'path' => "migrations/{$table}.php",
                'sha256' => hash('sha256', $table),
                'tables' => [$table],
                'alteredTables' => [],
                'indexes' => [],
                'hasTablesFalse' => false,
            ];
        }

        $this->plan = new SchemaPlan(
            releaseId: 'bench-r1',
            profile: 'studio',
            connection: 'app',
            database: 'flexcms',
            schemaName: 'public',
            groups: [],
            migrations: $migrations,
            prefixOwners: ['cms_' => 'flexcms/core'],
            tableOwners: $tableOwners,
            compatibilityIssues: [],
            planDigest: str_repeat('a', 64),
            expectedCatalog: $this->expected(),
        );

        $this->moduleDeltas = [
            'studio/pickup' => $this->buildDeltaSnapshot('studio/pickup', 'cst_pickup_points'),
            'flexcms/forms' => $this->buildDeltaSnapshot('flexcms/forms', 'frm_submissions'),
        ];
    }

    #[Revs(50)]
    #[Iterations(5)]
    #[AfterMethods('checkCleanSnapshots')]
    public function benchCompareCleanSnapshots(): void
    {
        $this->diff = $this->comparator()->compareSnapshots($this->expected(), $this->expected(), $this->plan());
    }

    public function checkCleanSnapshots(): void
    {
        if (! $this->diff instanceof SchemaDiff || ! $this->diff->matches || $this->diff->state !== SchemaDiff::STATE_APPLIED_CLEAN
            || $this->diff->journalApplied !== $this->plan()->migrationNames()) {
            throw new UnexpectedValueException('Expected a clean catalog with all migrations applied.');
        }
    }

    #[Revs(50)]
    #[Iterations(5)]
    #[AfterMethods('checkDriftedSnapshots')]
    public function benchCompareDriftedSnapshots(): void
    {
        $this->diff = $this->comparator()->compareSnapshots($this->drifted(), $this->expected(), $this->plan());
    }

    public function checkDriftedSnapshots(): void
    {
        $diff = $this->diff;
        if (! $diff instanceof SchemaDiff || $diff->matches || $diff->state !== SchemaDiff::STATE_STRUCTURE_MISMATCH
            || array_column($diff->changed, 'name') !== ['cms_pages.slug']
            || array_column($diff->missing, 'name') !== ['chk_cms_pages_slug']
            || array_column($diff->extra, 'name') !== ['idx_cms_pages_extra']
            || array_column($diff->ownerMismatch, 'name') !== ['cms_revisions']) {
            throw new UnexpectedValueException('Expected column, constraint, index and owner drift.');
        }
    }

    #[Revs(50)]
    #[Iterations(5)]
    #[AfterMethods('checkComposedSnapshot')]
    public function benchComposeSnapshots(): void
    {
        $this->composed = $this->expected()->compose($this->moduleDeltas);
    }

    public function checkComposedSnapshot(): void
    {
        $snapshot = $this->composed ?? throw new UnexpectedValueException('Missing composed catalog.');
        $owners = [];
        foreach ($snapshot->moduleRecords as $claim) {
            $owners[$claim->key()] = $claim->module;
        }
        if (count($snapshot->schemaTables()) !== 20 || count($owners) !== 24
            || ! isset($snapshot->relations['cst_pickup_points'], $snapshot->relations['frm_submissions'])
            || ($owners['central:table:cms_pages'] ?? null) !== 'flexcms/core'
            || ($owners['tenant:table:cst_pickup_points'] ?? null) !== 'studio/pickup'
            || ($owners['tenant:table:frm_submissions'] ?? null) !== 'flexcms/forms') {
            throw new UnexpectedValueException('Expected both module tables and their scoped ownership claims.');
        }
    }

    /** @return array<string, mixed> */
    private function buildCatalogArray(int $tableCount): array
    {
        $tables = ['cms_pages', 'cms_revisions', 'cms_drafts', 'cms_routes', 'cms_sections', 'cms_menus'];
        for ($i = count($tables); $i < $tableCount; $i++) {
            $tables[] = sprintf('cms_entity_%02d', $i);
        }

        $relations = [];
        $columns = [];
        $constraints = [];
        $indexes = [];
        $moduleRecords = [];
        $journal = [];

        foreach ($tables as $idx => $table) {
            $relations[$table] = [
                'nspname' => 'public',
                'relkind' => 'r',
                'role_name' => 'flexcms_app',
                'relpersistence' => 'p',
                'relrowsecurity' => false,
                'relforcerowsecurity' => false,
                'relacl' => '{}',
            ];
            $columns[$table] = [
                [
                    'attname' => 'id',
                    'data_type' => 'uuid',
                    'attnotnull' => true,
                    'attidentity' => '',
                    'attgenerated' => '',
                    'collname' => null,
                    'default_expression' => null,
                ],
                [
                    'attname' => 'slug',
                    'data_type' => 'character varying(255)',
                    'attnotnull' => true,
                    'attidentity' => '',
                    'attgenerated' => '',
                    'collname' => 'default',
                    'default_expression' => null,
                ],
                [
                    'attname' => 'payload',
                    'data_type' => 'jsonb',
                    'attnotnull' => true,
                    'attidentity' => '',
                    'attgenerated' => '',
                    'collname' => null,
                    'default_expression' => "'{}'::jsonb",
                ],
            ];
            $constraints[$table] = [
                "pk_{$table}" => [
                    'contype' => 'p',
                    'convalidated' => true,
                    'condeferrable' => false,
                    'condeferred' => false,
                    'definition' => 'PRIMARY KEY (id)',
                ],
                "chk_{$table}_slug" => [
                    'contype' => 'c',
                    'convalidated' => true,
                    'condeferrable' => false,
                    'condeferred' => false,
                    'definition' => "CHECK ((slug <> ''::text))",
                ],
            ];
            $indexes[$table] = [
                "pk_{$table}" => [
                    'indisprimary' => true,
                    'indisunique' => true,
                    'indnullsnotdistinct' => false,
                    'indisready' => true,
                    'indisvalid' => true,
                    'definition' => "CREATE UNIQUE INDEX pk_{$table} ON public.{$table} USING btree (id)",
                    'predicate' => null,
                ],
            ];
            $moduleRecords[] = new ModuleOwnership(ModuleJournal::Central, 'flexcms/core', 'table', $table);
            $journal[] = [
                'migration' => sprintf('2026_12_15_%06d_create_%s', $idx + 1, $table),
                'batch' => 1,
            ];
        }

        return [
            'relations' => $relations,
            'columns' => $columns,
            'constraints' => $constraints,
            'indexes' => $indexes,
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => ModuleOwnership::rows($moduleRecords),
            'journal' => $journal,
        ];
    }

    private function buildDeltaSnapshot(string $owner, string $table): SchemaCatalogSnapshot
    {
        return SchemaCatalogSnapshot::fromNormalizedArray([
            'relations' => [
                $table => [
                    'nspname' => 'public',
                    'relkind' => 'r',
                    'role_name' => 'flexcms_app',
                    'relpersistence' => 'p',
                    'relrowsecurity' => false,
                    'relforcerowsecurity' => false,
                    'relacl' => '{}',
                ],
            ],
            'columns' => [
                $table => [
                    [
                        'attname' => 'id',
                        'data_type' => 'uuid',
                        'attnotnull' => true,
                        'attidentity' => '',
                        'attgenerated' => '',
                        'collname' => null,
                        'default_expression' => null,
                    ],
                ],
            ],
            'constraints' => [],
            'indexes' => [
                $table => [
                    "pk_{$table}" => [
                        'indisprimary' => true,
                        'indisunique' => true,
                        'indnullsnotdistinct' => false,
                        'indisready' => true,
                        'indisvalid' => true,
                        'definition' => "CREATE UNIQUE INDEX pk_{$table} ON public.{$table} USING btree (id)",
                        'predicate' => null,
                    ],
                ],
            ],
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => ModuleOwnership::rows([
                new ModuleOwnership(ModuleJournal::Tenant, $owner, 'table', $table),
                new ModuleOwnership(ModuleJournal::Tenant, $owner, 'column', "{$table}.id"),
                new ModuleOwnership(ModuleJournal::Tenant, $owner, 'index', "pk_{$table}"),
            ]),
        ], 'app', 'flexcms', 'public');
    }

    private function comparator(): CompareSchema
    {
        return $this->comparator ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function expected(): SchemaCatalogSnapshot
    {
        return $this->expected ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function drifted(): SchemaCatalogSnapshot
    {
        return $this->drifted ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function plan(): SchemaPlan
    {
        return $this->plan ?? throw new \LogicException('Benchmark not initialized.');
    }
}
