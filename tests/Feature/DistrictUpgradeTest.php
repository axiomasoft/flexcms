<?php

declare(strict_types=1);

namespace Tests\Feature;

use Examples\PickupDemo\Commands\BackfillDistrict;
use Examples\PickupDemo\Commands\DistrictBatch;
use Examples\PickupDemo\Commands\MapDistrictDirectory;
use Examples\PickupDemo\Exceptions\PickupDomainException;
use Examples\PickupDemo\Internal\PointChange;
use Examples\PickupDemo\Internal\PointRows;
use Examples\PickupDemo\LegacyV1\LegacyPointV1Client;
use Examples\PickupDemo\PickupModule;
use Examples\PickupDemo\Queries\ListPickupPoints;
use Examples\PickupDemo\Queries\PointSelection;
use Examples\PickupDemo\Schema\PickupSchemaSets;
use Examples\PickupDemo\Types\PickupPointType;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Blueprints\Compiler\FormProposal;
use FlexCMS\Content\Blueprints\Compiler\ProposalImporter;
use FlexCMS\Content\Blueprints\Compiler\SchemaSnapshot;
use FlexCMS\Content\Blueprints\Snapshots\HistoricalSnapshotLoader;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\Sites\Viewer;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Tests\Feature\Pickup\PickupTestCase;

require_once __DIR__.'/Pickup/PickupTestCase.php';

/**
 * Implements the 5 verification scenarios from plan/product-launch/wave1/tasks/T07.md:
 * EquivalentPlan, ResumeBehindCursor, ParallelCorrection, InvalidPlan, ReadOldSnapshot.
 */
final class DistrictUpgradeTest extends PickupTestCase
{
    public function test_equivalent_plan(): void
    {
        $compiler = new CompileType;
        $v1Lock = SchemaSnapshot::fromFile($this->repoRoot.'/examples/studio-pickup-demo/tests/Fixtures/v1/schema.lock.json');

        $gitPlan = $compiler->handle(PickupPointType::describeV2(), $v1Lock);
        $formPlan = (new ProposalImporter($compiler))->handle(
            new FormProposal(
                baseDigest: $v1Lock->digest,
                operation: 'add_field',
                fieldId: 'pickup.district',
                payload: [
                    'column' => 'district',
                    'kind' => 'text',
                    'max' => 120,
                    'label' => 'Район',
                    'requiredOnCreate' => true,
                    'nullableDuringTransition' => true,
                    'exposeAs' => 'district',
                    'checkName' => 'district',
                    'checkExpression' => "district IS NULL OR btrim(district) <> ''",
                ],
            ),
            PickupPointType::describeV1(),
            $v1Lock,
        );

        self::assertSame($gitPlan->planDigest, $formPlan->planDigest);
        self::assertSame($gitPlan->sqlStatements, $formPlan->sqlStatements);
        self::assertSame($gitPlan->formRules, $formPlan->formRules);
        self::assertSame($gitPlan->readableFields, $formPlan->readableFields);
        self::assertSame($gitPlan->migrationPhp, $formPlan->migrationPhp);

        // Apply pinned v1 on t07_v1v2 via StudioSchemaManifest, seed v1 rows BEFORE DDL v2,
        // upgrade to pinned v2, backfill, and compare against separate clean v2 DB (t07_v2clean)!
        $v1v2Db = (string) (getenv('T07_DB_V1V2') ?: "t07_v1v2_{$this->profile}");
        $v2CleanDb = (string) (getenv('T07_DB_V2CLEAN') ?: "t07_v2clean_{$this->profile}");

        $v1App = $this->bootIsolatedSchemaApp([
            new PickupSchemaSets($this->studioManifest->migrationsPath(1), 1),
        ]);
        $dbmV1 = $v1App->make(DatabaseManager::class);
        $this->guard->resetPublicSchema($dbmV1->connection('t07_v1v2'), $v1v2Db);
        $dbmV1->purge('t07_v1v2');

        $appliedV1 = $this->applyStudioSetOnConnection(
            app: $v1App,
            connection: 't07_v1v2',
            database: $v1v2Db,
            studioVersion: 1,
            includeCoreSets: true,
        );

        // Seed v1 rows BEFORE upgrading to v2 (explicitly asserting no `district` column yet!)
        $this->seedBulkPointsPg($this->siteA, 'c1', 200, db: $dbmV1->connection('t07_v1v2'), assertV1Schema: true);

        // Upgrade filled v1 DB -> v2 using pinned StudioSchemaManifest v2
        $v2App = $this->bootIsolatedSchemaApp([
            new PickupSchemaSets($this->studioManifest->migrationsPath(2), 2),
        ]);
        $upgraded = $this->applyStudioSetOnConnection(
            app: $v2App,
            connection: 't07_v1v2',
            database: $v1v2Db,
            studioVersion: 2,
            includeCoreSets: false,
            previousCatalog: $appliedV1['snapshot'],
        );
        self::assertSame(['2026_12_15_810020_add_cst_district'], $upgraded['report']->applied);

        // Fresh clean v2 install on t07_v2clean using pinned StudioSchemaManifest v2
        $dbmV2 = $v2App->make(DatabaseManager::class);
        $this->guard->resetPublicSchema($dbmV2->connection('t07_v2clean'), $v2CleanDb);
        $dbmV2->purge('t07_v2clean');

        $cleanV2 = $this->applyStudioSetOnConnection(
            app: $v2App,
            connection: 't07_v2clean',
            database: $v2CleanDb,
            studioVersion: 2,
            includeCoreSets: true,
        );

        $compare = new CompareSchema($dbmV2, $v2App->make(SchemaMigrator::class));
        $crossDiff = $compare->compareSnapshots($upgraded['snapshot'], $cleanV2['snapshot'], $cleanV2['plan']);
        self::assertTrue($crossDiff->matches, 'Upgraded v1->v2 catalog must match clean v2 byte-for-byte');
        self::assertSame($cleanV2['snapshot']->catalogDigest, $upgraded['snapshot']->catalogDigest);

        // Confirm separate column claim (`cst_pickup_points.district`) and state table claim (`cst_pickup_district_state`) in mod_records
        $districtClaims = array_values(array_filter(
            $upgraded['snapshot']->moduleRecords,
            static fn (array $r): bool => $r['module_name'] === PickupModule::PACKAGE
                && $r['record_type'] === 'column'
                && $r['reference'] === 'cst_pickup_points.district',
        ));
        $stateTableClaims = array_values(array_filter(
            $upgraded['snapshot']->moduleRecords,
            static fn (array $r): bool => $r['module_name'] === PickupModule::PACKAGE
                && $r['record_type'] === 'table'
                && $r['reference'] === 'cst_pickup_district_state',
        ));
        self::assertCount(1, $districtClaims);
        self::assertCount(1, $stateTableClaims);

        // Populate matching rows in clean v2 DB and compare ListPickupPoints projections
        $connUp = $dbmV2->connection('t07_v1v2');
        $connCl = $dbmV2->connection('t07_v2clean');
        $connUp->statement(
            "UPDATE cst_pickup_points SET district = CASE WHEN (substring(id from 2)::int % 2) = 1 THEN 'Северный' ELSE 'Южный' END
             WHERE installation_id = ? AND site_id = ? AND locale = ?",
            [$this->siteA->installationId, $this->siteA->siteId, $this->siteA->locale],
        );
        $this->seedBulkPointsPg($this->siteA, 'c1', 200, db: $connCl, assertV1Schema: false);
        $connCl->statement(
            "UPDATE cst_pickup_points SET district = CASE WHEN (substring(id from 2)::int % 2) = 1 THEN 'Северный' ELSE 'Южный' END
             WHERE installation_id = ? AND site_id = ? AND locale = ?",
            [$this->siteA->installationId, $this->siteA->siteId, $this->siteA->locale],
        );

        $listUpgraded = $this->asStaffA(fn () => (new ListPickupPoints(new PointRows($dbmV2, null, 't07_v1v2')))
            ->handle($this->siteA, app(Viewer::class), new PointSelection(cityId: 'c1', readerVersion: 2)));
        $listClean = $this->asStaffA(fn () => (new ListPickupPoints(new PointRows($dbmV2, null, 't07_v2clean')))
            ->handle($this->siteA, app(Viewer::class), new PointSelection(cityId: 'c1', readerVersion: 2)));
        self::assertSame($listClean->toArray(), $listUpgraded->toArray(), 'Upgraded v1->v2 projection must equal clean v2');
    }

    public function test_resume_behind_cursor(): void
    {
        $this->seedBulkPointsPg($this->siteA, 'c1', 10000);
        $directory = new MapDistrictDirectory(
            ambiguousAddresses: ['c1|Спорный перекрёсток, 99999' => ['Северный', 'Центральный']],
            prefixMap: [
                'Северная ул.,' => 'Северный',
                'Южная ул.,' => 'Южный',
            ],
        );

        $rows = new PointRows(app(DatabaseManager::class));
        $legacyV1 = new LegacyPointV1Client(app(DatabaseManager::class));
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        $cursorFile = $this->workDir.'/resume-cursor.json';

        // Pause at 60% (6,000 of 10,000 here; full 100,000 / 60,000 scale runs in PickupBackfillTest!)
        $part1 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(
                cursorFile: $cursorFile,
                batchSize: 2000,
                stopAfterProcessed: 6000,
            ),
        ));
        self::assertTrue($part1->paused);
        self::assertSame(6000, $part1->inspected);
        self::assertSame(6000, $part1->updated);
        self::assertSame('p006000', $part1->lastId);

        // Isolated v1 client inserts an earlier ID (`p000000`) BEHIND cursor while paused!
        $this->asStaffA(fn () => $legacyV1->createPoint($this->siteA, 'p000000', 'c1', 'Ранний пункт от N-1', 'Северная ул., д. 0'));

        // Resume + mandatory sweep from start
        $part2 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(
                cursorFile: $cursorFile,
                batchSize: 2000,
                sweepNullsFromStart: true,
            ),
        ));

        self::assertFalse($part2->paused);
        self::assertTrue($part2->sweepPerformed);
        self::assertSame(2, $part2->remainingNullCount);
        self::assertSame(['p009999', 'p010000'], array_column($part2->disputed, 'id'));

        $early = $this->readPointInFreshConnection($this->siteA, 'p000000');
        self::assertNotNull($early);
        self::assertSame('Северный', $early['district']);
        self::assertSame(2, (int) $early['version']);

        foreach (['p009999', 'p010000'] as $disputedId) {
            $row = $this->readPointInFreshConnection($this->siteA, $disputedId);
            self::assertNotNull($row);
            self::assertNull($row['district']);
        }

        $this->assertEpochCloseDrainReopen();
    }

    public function test_parallel_correction(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $legacyV1 = new LegacyPointV1Client(app(DatabaseManager::class));
        $this->asStaffA(function () use ($rows, $legacyV1): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $legacyV1->createPoint($this->siteA, 'p001', 'c1', 'Пункт 1', 'Северная ул., д. 1');
            $legacyV1->createPoint($this->siteA, 'p002', 'c1', 'Пункт 2', 'Южная ул., д. 2');
        });

        $directory = new MapDistrictDirectory(prefixMap: [
            'Северная ул.,' => 'Северный',
            'Южная ул.,' => 'Южный',
        ]);
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);

        $injected = false;
        $result = $this->asStaffA(function () use ($backfill, &$injected) {
            return $backfill->handle(
                $this->siteA,
                app(Viewer::class),
                new DistrictBatch(
                    cursorFile: $this->workDir.'/parallel-cursor.json',
                    batchSize: 10,
                    sweepNullsFromStart: false,
                    beforeCasHook: function () use (&$injected): void {
                        if ($injected) {
                            return;
                        }
                        $injected = true;
                        $this->runOnIndependentConnection(function (Connection $peer): void {
                            $updated = $peer->table('cst_pickup_points')
                                ->where('installation_id', $this->siteA->installationId)
                                ->where('site_id', $this->siteA->siteId)
                                ->where('locale', $this->siteA->locale)
                                ->where('id', 'p001')
                                ->where('version', 1)
                                ->update(['district' => 'Восточный (ручной)', 'version' => 2]);
                            self::assertSame(1, $updated);
                        });
                    },
                ),
            );
        });

        self::assertTrue($injected);
        self::assertSame(1, $result->updated);
        self::assertSame(1, $result->conflicts);
        self::assertSame('p001', $result->conflictDetails[0]['id']);
        self::assertSame('manual_correction_preserved', $result->conflictDetails[0]['outcome']);

        $p1 = $this->readPointInFreshConnection($this->siteA, 'p001');
        $p2 = $this->readPointInFreshConnection($this->siteA, 'p002');
        self::assertSame('Восточный (ручной)', $p1['district']);
        self::assertSame(2, (int) $p1['version']);
        self::assertSame('Южный', $p2['district']);
        self::assertSame(2, (int) $p2['version']);

        // Even after parallel raw manual edit without state row, reconcile(remediateStale: true) preserves p001 fail-closed!
        $rec = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), remediateStale: true));
        self::assertSame(0, $rec->remediated);
        self::assertSame('Восточный (ручной)', $this->readPointInFreshConnection($this->siteA, 'p001')['district']);

        $this->assertEpochCloseDrainReopen();
    }

    public function test_invalid_plan(): void
    {
        $v1v2Db = (string) (getenv('T07_DB_V1V2') ?: "t07_v1v2_{$this->profile}");
        $badDir = $this->workDir.'/bad-concurrently';
        mkdir($badDir, 0755, true);
        copy(
            $this->repoRoot.'/examples/studio-pickup-demo/database/migrations/tenant/2026_12_15_810010_create_cst_pickup_tables.php',
            $badDir.'/2026_12_15_810010_create_cst_pickup_tables.php',
        );
        file_put_contents($badDir.'/2026_12_15_810025_bad_concurrent_index.php', <<<'PHP'
<?php
declare(strict_types=1);
use Packman\Schema\Laravel\PackmanMigration;
return new class extends PackmanMigration {
    protected function hasTables(): bool { return false; }
    public function up(): void {
        $this->db()->statement('CREATE INDEX CONCURRENTLY cst_pickup_points_bad_ix ON cst_pickup_points (title)');
    }
};
PHP);

        $badProvider = new class($badDir) implements SchemaSetProvider
        {
            public function __construct(private string $dir) {}

            public function sets(): array
            {
                return [new SchemaSet(
                    package: PickupModule::PACKAGE,
                    name: 'tenant',
                    scope: SchemaScope::Tenant,
                    path: $this->dir,
                    version: 2,
                    drivers: ['pgsql'],
                    lifecycle: SchemaLifecycle::Module,
                    prerequisiteSets: ['packman/modules:tenant'],
                )];
            }
        };

        $badApp = $this->bootIsolatedSchemaApp([$badProvider]);
        $dbm = $badApp->make(DatabaseManager::class);
        $this->guard->resetPublicSchema($dbm->connection('t07_v1v2'), $v1v2Db);
        $dbm->purge('t07_v1v2');

        $compare = new CompareSchema($dbm, $badApp->make(SchemaMigrator::class));
        $beforeSnap = $compare->captureSnapshot('t07_v1v2', 'public');

        $profileSpec = $this->schemaMap['profiles'][$this->profile];
        $allowed = [...array_values($profileSpec['connections']['app']['allowedSetIds']), PickupModule::SET_ID];
        $trustedRoots = $this->buildTrustedRoots($badApp, $this->workDir);

        // Case 1: CONCURRENTLY inside module migration set -> rejected BEFORE DDL
        $badExpectedSets = $this->studioManifest->buildExpectedSets($this->schemaMap, $this->profile, 2);
        $badExpectedSets[PickupModule::SET_ID]['migrations'] = [
            ['migration' => '2026_12_15_810010_create_cst_pickup_tables', 'sha256' => (string) hash_file('sha256', $badDir.'/2026_12_15_810010_create_cst_pickup_tables.php')],
            ['migration' => '2026_12_15_810025_bad_concurrent_index', 'sha256' => (string) hash_file('sha256', $badDir.'/2026_12_15_810025_bad_concurrent_index.php')],
        ];
        $policyConcurrently = new SchemaPolicy(
            releaseId: 't07-bad-concurrently',
            profile: $this->profile,
            expectedDatabase: $v1v2Db,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $profileSpec['ownerPrefixes'],
            packageTablePrefixes: $profileSpec['packageTablePrefixes'],
            expectedSets: $badExpectedSets,
        );
        $planner1 = new PlanSchema(
            sets: $badApp->make(SchemaSets::class),
            config: $badApp->make(ConfigRepository::class),
            migrator: $badApp->make('migrator'),
            policy: $policyConcurrently,
            moduleBoundaryAvailable: $badApp->bound(ModuleMigrationBoundary::class),
        );
        try {
            $planner1->handle($allowed, 't07_v1v2');
            self::fail('Expected SchemaPlanException(concurrent_index_forbidden)');
        } catch (SchemaPlanException $e) {
            self::assertSame('concurrent_index_forbidden', $e->errorCode);
        }

        // Case 2: Second package claiming `cst` prefix -> prefix_conflict BEFORE DDL
        $policyTwoCst = new SchemaPolicy(
            releaseId: 't07-two-cst',
            profile: $this->profile,
            expectedDatabase: $v1v2Db,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $profileSpec['ownerPrefixes'] + ['studio/other-vendor' => 'cst'],
            packageTablePrefixes: $profileSpec['packageTablePrefixes'],
            expectedSets: $badExpectedSets,
        );
        $planner2 = new PlanSchema(
            sets: $badApp->make(SchemaSets::class),
            config: $badApp->make(ConfigRepository::class),
            migrator: $badApp->make('migrator'),
            policy: $policyTwoCst,
            moduleBoundaryAvailable: $badApp->bound(ModuleMigrationBoundary::class),
        );
        try {
            $planner2->handle($allowed, 't07_v1v2');
            self::fail('Expected SchemaPlanException(prefix_conflict)');
        } catch (SchemaPlanException $e) {
            self::assertSame('prefix_conflict', $e->errorCode);
        }

        // Case 3 (T07-R1-08): Editing a committed migration file MUST be blocked by pinned StudioSchemaManifest hashes!
        $tamperedDir = $this->workDir.'/tampered-v2';
        mkdir($tamperedDir, 0755, true);
        copy(
            $this->repoRoot.'/examples/studio-pickup-demo/database/migrations/tenant/2026_12_15_810010_create_cst_pickup_tables.php',
            $tamperedDir.'/2026_12_15_810010_create_cst_pickup_tables.php',
        );
        $v2Content = (string) file_get_contents($this->repoRoot.'/examples/studio-pickup-demo/database/migrations/tenant/2026_12_15_810020_add_cst_district.php');
        file_put_contents($tamperedDir.'/2026_12_15_810020_add_cst_district.php', $v2Content."\n// tampered migration file\n");

        $tamperedApp = $this->bootIsolatedSchemaApp([
            new PickupSchemaSets($tamperedDir, 2),
        ]);
        $pinnedExpectedSets = $this->studioManifest->buildExpectedSets($this->schemaMap, $this->profile, 2);
        $policyPinned = new SchemaPolicy(
            releaseId: 't07-tampered-v2',
            profile: $this->profile,
            expectedDatabase: $v1v2Db,
            allowedSetIds: $allowed,
            trustedRoots: $this->buildTrustedRoots($tamperedApp, $this->workDir),
            ownerPrefixes: $profileSpec['ownerPrefixes'],
            packageTablePrefixes: $profileSpec['packageTablePrefixes'],
            expectedSets: $pinnedExpectedSets,
        );
        $planner3 = new PlanSchema(
            sets: $tamperedApp->make(SchemaSets::class),
            config: $tamperedApp->make(ConfigRepository::class),
            migrator: $tamperedApp->make('migrator'),
            policy: $policyPinned,
            moduleBoundaryAvailable: $tamperedApp->bound(ModuleMigrationBoundary::class),
        );
        try {
            $planner3->handle($allowed, 't07_v1v2');
            self::fail('Expected SchemaPlanException on tampered migration file against pinned StudioSchemaManifest');
        } catch (SchemaPlanException $e) {
            self::assertSame('migration_hash_mismatch', $e->errorCode);
        }

        // Verify in fresh PG connection that journal and catalog are 100% untouched (no history row, no tables)
        $dbm->purge('t07_v1v2');
        $afterSnap = $compare->captureSnapshot('t07_v1v2', 'public');
        self::assertSame($beforeSnap->catalogDigest, $afterSnap->catalogDigest);
        self::assertSame([], $afterSnap->journal);
        self::assertFalse($afterSnap->hasJournalTable);
    }

    public function test_read_old_snapshot(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $legacyV1 = new LegacyPointV1Client(app(DatabaseManager::class));
        $fixturePath = $this->repoRoot.'/examples/studio-pickup-demo/tests/Fixtures/v1/snapshot-r7.json';
        $r7 = (new HistoricalSnapshotLoader(
            trustedSiteId: $this->siteA->siteId,
            trustedRevision: 'r7',
            trustedGeneration: 'g41',
            authority: 'flexcms/historical-archive',
            expectedSha256: '095337c0f948f917f21ced2c4b5084fd1db0ad3276f4d89c9c726bb23d18173f',
        ))->loadFile($this->siteA, $fixturePath);

        // Old v1 reader reads confirmed r7 cleanly without requiring district
        $reader = new ListPickupPoints($rows);
        $oldRead = $this->asGuestA(fn () => $reader->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 1, snapshot: $r7),
        ));
        self::assertSame(1, $oldRead->readerVersion);
        self::assertCount(2, $oldRead->items);
        self::assertSame('info1', $oldRead->items[0]['id']);
        self::assertArrayNotHasKey('district', $oldRead->items[0]);

        // Isolated v1 writer still writes cards without district while v2 writer writes cards with district
        $this->asStaffA(function () use ($rows, $legacyV1): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $legacyV1->createPoint($this->siteA, 'old-format-1', 'c1', 'Карточка v1', 'Северная ул., д. 10');
            $rows->createPointV2($this->siteA, new PointChange(
                id: 'new-format-2',
                cityId: 'c1',
                title: 'Карточка v2',
                address: 'Южная ул., д. 20',
                district: 'Южный',
            ));
        });

        // Both formats are readable by v1 and v2 readers
        $bothV1 = $this->asStaffA(fn () => $reader->handle(
            $this->siteA,
            app(Viewer::class),
            new PointSelection(cityId: 'c1', readerVersion: 1),
        ));
        $bothV2 = $this->asStaffA(fn () => $reader->handle(
            $this->siteA,
            app(Viewer::class),
            new PointSelection(cityId: 'c1', readerVersion: 2),
        ));

        self::assertSame(['new-format-2', 'old-format-1'], array_column($bothV1->items, 'id'));
        self::assertSame(['new-format-2', 'old-format-1'], array_column($bothV2->items, 'id'));
        self::assertArrayNotHasKey('district', $bothV1->items[0]);
        self::assertSame('Южный', $bothV2->items[0]['district']);
        self::assertNull($bothV2->items[1]['district']);

        // V2 create without district is rejected before transaction
        $ticketsBefore = $this->assertCleanScopeTickets();
        try {
            $this->asStaffA(fn () => $rows->createPointV2($this->siteA, new PointChange(
                id: 'bad-v2',
                cityId: 'c1',
                title: 'Без района',
                address: 'Северная ул., д. 99',
            )));
            self::fail('Expected PickupDomainException(invalid_district)');
        } catch (PickupDomainException $e) {
            self::assertSame('invalid_district', $e->errorCode);
        }
        self::assertSame($ticketsBefore, $this->assertCleanScopeTickets());
    }
}
