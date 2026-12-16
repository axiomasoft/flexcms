<?php

declare(strict_types=1);

namespace Tests\Feature;

use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\SchemaTool\CompileType;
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
use Studio\Pickup\Commands\BackfillDistrict;
use Studio\Pickup\Commands\DistrictBatch;
use Studio\Pickup\Commands\MapDistrictDirectory;
use Studio\Pickup\Exceptions\PickupDomainException;
use Studio\Pickup\Internal\PointChange;
use Studio\Pickup\Internal\PointRows;
use Studio\Pickup\PickupModule;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointSelection;
use Studio\Pickup\Queries\RecordSnapshot;
use Studio\Pickup\Schema\FormProposal;
use Studio\Pickup\Schema\PickupSchemaSets;
use Studio\Pickup\Schema\ProposalImporter;
use Studio\Pickup\Schema\SchemaSnapshot;
use Studio\Pickup\Types\PickupPointType;
use Tests\Feature\Pickup\PickupTestCase;

require_once __DIR__.'/Pickup/PickupTestCase.php';

/**
 * Implements the 5 verification scenarios from plan/product-launch/wave1/tasks/T07.md:
 * EquivalentPlan, ResumeBehindCursor, ParallelCorrection, InvalidPlan, ReadOldSnapshot.
 */
final class DistrictUpgradeTest extends PickupTestCase
{
    public function testEquivalentPlan(): void
    {
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/schema.lock.json');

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

        // Apply v1 -> v2 on t07_v1v2 and clean v2 on t07_v2clean via real T02 ApplySchema + CompareSchema
        $v1v2Db = (string) (getenv('T07_DB_V1V2') ?: "t07_v1v2_{$this->profile}");
        $v2CleanDb = (string) (getenv('T07_DB_V2CLEAN') ?: "t07_v2clean_{$this->profile}");

        $v1App = $this->bootIsolatedSchemaApp([
            new PickupSchemaSets($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1', 1),
        ]);
        $dbmV1 = $v1App->make(DatabaseManager::class);
        $this->guard->resetPublicSchema($dbmV1->connection('t07_v1v2'), $v1v2Db);
        $dbmV1->purge('t07_v1v2');

        $appliedV1 = $this->applyStudioSetOnConnection(
            app: $v1App,
            connection: 't07_v1v2',
            database: $v1v2Db,
            studioMigrationsPath: $this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1',
            studioVersion: 1,
            includeCoreSets: true,
        );

        // Upgrade same DB from v1 -> v2 with generated migration
        $v2App = $this->bootIsolatedSchemaApp([
            new PickupSchemaSets($this->repoRoot.'/packages/studio-pickup/database/migrations/tenant', 2),
        ]);
        $upgraded = $this->applyStudioSetOnConnection(
            app: $v2App,
            connection: 't07_v1v2',
            database: $v1v2Db,
            studioMigrationsPath: $this->repoRoot.'/packages/studio-pickup/database/migrations/tenant',
            studioVersion: 2,
            includeCoreSets: false,
            previousCatalog: $appliedV1['snapshot'],
        );
        self::assertSame(['2026_12_15_810020_add_cst_district'], $upgraded['report']->applied);

        // Fresh clean v2 install on t07_v2clean
        $dbmV2 = $v2App->make(DatabaseManager::class);
        $this->guard->resetPublicSchema($dbmV2->connection('t07_v2clean'), $v2CleanDb);
        $dbmV2->purge('t07_v2clean');

        $cleanV2 = $this->applyStudioSetOnConnection(
            app: $v2App,
            connection: 't07_v2clean',
            database: $v2CleanDb,
            studioMigrationsPath: $this->repoRoot.'/packages/studio-pickup/database/migrations/tenant',
            studioVersion: 2,
            includeCoreSets: true,
        );

        $compare = new CompareSchema($dbmV2, $v2App->make(SchemaMigrator::class));
        $crossDiff = $compare->compareSnapshots($upgraded['snapshot'], $cleanV2['snapshot'], $cleanV2['plan']);
        self::assertTrue($crossDiff->matches, 'Upgraded v1->v2 catalog must match clean v2 byte-for-byte');
        self::assertSame($cleanV2['snapshot']->catalogDigest, $upgraded['snapshot']->catalogDigest);

        // Confirm separate column ownership claim in mod_records for cst_pickup_points.district
        $districtClaims = array_values(array_filter(
            $upgraded['snapshot']->moduleRecords,
            static fn (array $r): bool => $r['module_name'] === PickupModule::PACKAGE
                && $r['record_type'] === 'column'
                && $r['reference'] === 'cst_pickup_points.district',
        ));
        self::assertCount(1, $districtClaims);

        // Compare public projections (ListPickupPoints) between upgraded v1->v2 DB and clean v2 DB on identical data
        foreach (['t07_v1v2', 't07_v2clean'] as $connName) {
            $conn = $dbmV2->connection($connName);
            $conn->table('cst_cities')->insert([
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'id' => 'c1',
                'locale' => $this->siteA->locale,
                'title' => 'Новосибирск',
                'version' => 1,
            ]);
            $conn->table('cst_pickup_points')->insert([
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'id' => 'info1',
                'locale' => $this->siteA->locale,
                'version' => 1,
                'title' => 'Пункт на площади',
                'address' => 'Тестовая площадь, 1',
                'city_id' => 'c1',
                'hours_text' => '09:00-21:00',
                'district' => 'Северный',
            ]);
        }
        $listUpgraded = $this->asStaffA(fn () => (new ListPickupPoints(new PointRows($dbmV2, null, 't07_v1v2')))
            ->handle($this->siteA, app(Viewer::class), new PointSelection(cityId: 'c1', readerVersion: 2)));
        $listClean = $this->asStaffA(fn () => (new ListPickupPoints(new PointRows($dbmV2, null, 't07_v2clean')))
            ->handle($this->siteA, app(Viewer::class), new PointSelection(cityId: 'c1', readerVersion: 2)));
        self::assertSame($listClean->toArray(), $listUpgraded->toArray(), 'Upgraded v1->v2 projection must equal clean v2');
    }

    public function testResumeBehindCursor(): void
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
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        $cursorFile = $this->workDir.'/resume-cursor.json';
        $ledgerFile = $this->workDir.'/resume-ledger.json';

        // Pause at 60% (6,000 of 10,000 here; full 100,000 / 60,000 scale runs in PickupBackfillTest!)
        $part1 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(
                cursorFile: $cursorFile,
                ledgerFile: $ledgerFile,
                batchSize: 2000,
                stopAfterProcessed: 6000,
            ),
        ));
        self::assertTrue($part1->paused);
        self::assertSame(6000, $part1->inspected);
        self::assertSame(6000, $part1->updated);
        self::assertSame('p006000', $part1->lastId);

        // Old N-1 writer inserts an earlier ID (`p000000`) BEHIND cursor while paused!
        $this->asStaffA(fn () => $rows->createPointV1($this->siteA, new PointChange(
            id: 'p000000',
            cityId: 'c1',
            title: 'Ранний пункт от N-1',
            address: 'Северная ул., д. 0',
        )));

        // Resume + mandatory sweep from start
        $part2 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(
                cursorFile: $cursorFile,
                ledgerFile: $ledgerFile,
                batchSize: 2000,
                sweepNullsFromStart: true,
            ),
        ));

        self::assertFalse($part2->paused);
        self::assertTrue($part2->sweepPerformed);
        self::assertSame(2, $part2->remainingNullCount);
        self::assertSame(['p009999', 'p010000'], array_column($part2->disputed, 'id'));

        // Verify behind-cursor row p000000 was backfilled in fresh PG connection
        $early = $this->readPointInFreshConnection($this->siteA, 'p000000');
        self::assertNotNull($early);
        self::assertSame('Северный', $early['district']);
        self::assertSame(2, (int) $early['version']);

        // Disputed rows must remain NULL (never empty string)
        foreach (['p009999', 'p010000'] as $disputedId) {
            $row = $this->readPointInFreshConnection($this->siteA, $disputedId);
            self::assertNotNull($row);
            self::assertNull($row['district']);
        }

        $this->assertEpochCloseDrainReopen();
    }

    public function testParallelCorrection(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $rows->createPointV1($this->siteA, new PointChange(
                id: 'p001',
                cityId: 'c1',
                title: 'Пункт 1',
                address: 'Северная ул., д. 1',
            ));
            $rows->createPointV1($this->siteA, new PointChange(
                id: 'p002',
                cityId: 'c1',
                title: 'Пункт 2',
                address: 'Южная ул., д. 2',
            ));
        });

        $directory = new MapDistrictDirectory(prefixMap: [
            'Северная ул.,' => 'Северный',
            'Южная ул.,' => 'Южный',
        ]);
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        $ledgerFile = $this->workDir.'/parallel-ledger.json';

        $injected = false;
        $result = $this->asStaffA(function () use ($backfill, $ledgerFile, &$injected) {
            return $backfill->handle(
                $this->siteA,
                app(Viewer::class),
                new DistrictBatch(
                    cursorFile: $this->workDir.'/parallel-cursor.json',
                    ledgerFile: $ledgerFile,
                    batchSize: 10,
                    sweepNullsFromStart: false,
                    beforeCasHook: function () use (&$injected): void {
                        if ($injected) {
                            return;
                        }
                        $injected = true;
                        // Independent PG session/PID performs a manual correction between SELECT and CAS UPDATE!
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

        // Confirm in a fresh PG connection that manual edit was NOT overwritten!
        $p1 = $this->readPointInFreshConnection($this->siteA, 'p001');
        $p2 = $this->readPointInFreshConnection($this->siteA, 'p002');
        self::assertSame('Восточный (ручной)', $p1['district']);
        self::assertSame(2, (int) $p1['version']);
        self::assertSame('Южный', $p2['district']);
        self::assertSame(2, (int) $p2['version']);

        $this->assertEpochCloseDrainReopen();
    }

    public function testInvalidPlan(): void
    {
        $v1v2Db = (string) (getenv('T07_DB_V1V2') ?: "t07_v1v2_{$this->profile}");
        $badDir = $this->workDir.'/bad-concurrently';
        mkdir($badDir, 0755, true);
        copy(
            $this->repoRoot.'/packages/studio-pickup/database/migrations/tenant/2026_12_15_810010_create_cst_pickup_tables.php',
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
                    prerequisiteSets: ['axiomasoft/packman-modules:tenant'],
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
        $expectedSetsWithBad = $this->buildExpectedSetsWithStudio($badDir, 2);
        $policyConcurrently = new SchemaPolicy(
            releaseId: 't07-bad-concurrently',
            profile: $this->profile,
            expectedDatabase: $v1v2Db,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $profileSpec['ownerPrefixes'],
            packageTablePrefixes: $profileSpec['packageTablePrefixes'],
            expectedSets: $expectedSetsWithBad,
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
            expectedSets: $expectedSetsWithBad,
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

        // Verify in fresh PG connection that journal and catalog are 100% untouched (no history row, no tables)
        $dbm->purge('t07_v1v2');
        $afterSnap = $compare->captureSnapshot('t07_v1v2', 'public');
        self::assertSame($beforeSnap->catalogDigest, $afterSnap->catalogDigest);
        self::assertSame([], $afterSnap->journal);
        self::assertFalse($afterSnap->hasJournalTable);
    }

    public function testReadOldSnapshot(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $fixture = json_decode(
            (string) file_get_contents($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/snapshot-r7.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $r7 = RecordSnapshot::fromFixtureArray($this->siteA, $fixture);

        // Old v1 reader reads r7 cleanly without requiring district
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

        // Old v1 writer still writes cards without district while v2 writer writes cards with district
        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $rows->createPointV1($this->siteA, new PointChange(
                id: 'old-format-1',
                cityId: 'c1',
                title: 'Карточка v1',
                address: 'Северная ул., д. 10',
            ));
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
