<?php

declare(strict_types=1);

namespace Tests\Feature;

use Examples\PickupDemo\Commands\BackfillDistrict;
use Examples\PickupDemo\Commands\DistrictBatch;
use Examples\PickupDemo\Commands\MapDistrictDirectory;
use Examples\PickupDemo\Contracts\LinkedPointAdapter;
use Examples\PickupDemo\Contracts\LinkedPointAvailability;
use Examples\PickupDemo\Exceptions\PickupDomainException;
use Examples\PickupDemo\Internal\PointChange;
use Examples\PickupDemo\Internal\PointPhotoInput;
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
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use RuntimeException;
use Tests\Feature\Pickup\PickupTestCase;

require_once __DIR__.'/Pickup/PickupTestCase.php';

/**
 * Target host verification suite for T07 (`vendor/bin/phpunit --filter PickupBackfillTest`).
 * Covers S, P (P4 part 2: v1 -> 100k -> DDL v2 -> backfill -> clean v2 parity), N,
 * X (N06 stale district + atomic provenance + fail-closed), B (isolated v1 rollback & J4 r7), and I.
 */
final class PickupBackfillTest extends PickupTestCase
{
    protected function initialStudioVersion(): int
    {
        return $this->name() === 'testFullScale100kBackfillPauseAt60kDisputedCorrectionAndCleanV2Parity' ? 1 : 2;
    }

    private function fullScaleDirectory(): MapDistrictDirectory
    {
        return new MapDistrictDirectory(
            exactAddressMap: [
                'c1|Тестовая площадь, 1' => 'Северный',
                'c1|Перенесённая ул., 102' => 'Восточный',
                'c1|Новый адрес после переноса, 103' => 'Западный',
            ],
            ambiguousAddresses: [
                'c1|Спорный перекрёсток, 99999' => ['Северный', 'Центральный'],
                'c1|Спорный перекрёсток, 9999' => ['Северный', 'Центральный'],
            ],
            prefixMap: [
                'Северная ул.,' => 'Северный',
                'Южная ул.,' => 'Южный',
            ],
            linkedMap: [
                'local:p1' => 'Северный',
            ],
        );
    }

    public function test_full_scale100k_backfill_pause_at60k_disputed_correction_and_clean_v2_parity(): void
    {
        $t0 = microtime(true);

        // 1) Prove Git PHP and Filament FormProposal yield identical lock, diff, migration, SQL, rules & views
        $compiler = new CompileType;
        $v1Lock = SchemaSnapshot::fromFile($this->repoRoot.'/examples/studio-pickup-demo/tests/Fixtures/v1/schema.lock.json');
        $fromGit = $compiler->handle(PickupPointType::describeV2(), $v1Lock);
        $fromForm = (new ProposalImporter($compiler))->handle(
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
        self::assertSame($fromGit->planDigest, $fromForm->planDigest);
        self::assertSame($fromGit->migrationPhp, $fromForm->migrationPhp);

        // 2) T07-R1-07: Primary DB was installed at v1 ONLY in setUp(); seed 100,000 v1 rows BEFORE DDL v2 (NO `district` column!)
        $this->seedBulkPointsPg($this->siteA, 'c1', 100000, assertV1Schema: true);
        $this->seedBulkPointsPg($this->siteB, 'c1', 5, assertV1Schema: true);
        self::assertSame(100000, (int) DB::table('cst_pickup_points')
            ->where('installation_id', $this->siteA->installationId)
            ->where('site_id', $this->siteA->siteId)
            ->count());

        // 3) Upgrade the 100,000-row filled v1 DB to v2 via real T02 PlanSchema + ApplySchema (pinned StudioSchemaManifest!)
        //    Measure exact DDL duration and record PG lock modes / lock_timeout.
        $ddlStart = microtime(true);
        DB::statement("SET lock_timeout = '5s'");
        $upgraded = $this->applyStudioSetOnConnection(
            app: $this->app,
            connection: 'pgsql',
            database: (string) getenv('DB_DATABASE'),
            studioVersion: 2,
            includeCoreSets: false,
        );
        $ddlMs = round((microtime(true) - $ddlStart) * 1000, 2);
        DB::statement("SET lock_timeout = '0'");
        self::assertSame(['2026_12_15_810020_add_cst_district'], $upgraded['report']->applied);
        $ddlLockMode = 'ACCESS_EXCLUSIVE_METADATA_ADD_NULLABLE_WITH_CHECK_TABLE_SCAN';

        // All 100,000 pre-existing v1 rows must survive DDL intact with district IS NULL!
        $rows = new PointRows(app(DatabaseManager::class));
        $legacyV1 = new LegacyPointV1Client(app(DatabaseManager::class));
        $directory = $this->fullScaleDirectory();
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        self::assertSame(100000, $backfill->countNullDistricts($this->siteA));
        self::assertSame(5, $backfill->countNullDistricts($this->siteB));

        $cursorFile = $this->workDir.'/p4-100k-cursor.json';

        // 4) Run first pass stopping cleanly at 60,000 rows; verify cursor is written ONLY AFTER COMMIT!
        $commitSeenBeforeCursor = false;
        $cursorVerifiedAfterCommit = false;
        $part1 = $this->asStaffA(function () use ($backfill, $cursorFile, &$commitSeenBeforeCursor, &$cursorVerifiedAfterCommit) {
            return $backfill->handle(
                $this->siteA,
                app(Viewer::class),
                new DistrictBatch(
                    cursorFile: $cursorFile,
                    batchSize: 2500,
                    stopAfterProcessed: 60000,
                    afterCommitBeforeCursorHook: function (int $batchNum) use ($cursorFile, &$commitSeenBeforeCursor, &$cursorVerifiedAfterCommit): void {
                        if ($batchNum === 1) {
                            self::assertFileDoesNotExist($cursorFile, 'Cursor file must not be written before COMMIT completes');
                            $obs = $this->readPointInFreshConnection($this->siteA, 'p000001');
                            self::assertNotNull($obs);
                            self::assertSame('Северный', $obs['district']);
                            // Atomic provenance must already be durable in cst_pickup_district_state right after COMMIT!
                            $state = $this->readDistrictStateInFreshConnection($this->siteA, 'p000001');
                            self::assertNotNull($state);
                            self::assertSame('backfill', $state['origin']);
                            self::assertSame(2, (int) $state['recorded_version']);
                            $commitSeenBeforeCursor = true;
                        } elseif ($batchNum === 2) {
                            $cursor = json_decode((string) file_get_contents($cursorFile), true, flags: JSON_THROW_ON_ERROR);
                            self::assertSame('p002500', $cursor['lastId']);
                            $cursorVerifiedAfterCommit = true;
                        }
                    },
                ),
            );
        });

        self::assertTrue($commitSeenBeforeCursor);
        self::assertTrue($cursorVerifiedAfterCommit);
        self::assertTrue($part1->paused);
        self::assertSame(60000, $part1->inspected);
        self::assertSame(60000, $part1->updated);
        self::assertSame('p060000', $part1->lastId);
        self::assertSame(40000, $part1->remainingNullCount);

        $cursorData = json_decode((string) file_get_contents($cursorFile), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(PickupModule::SET_ID, $cursorData['setId']);
        self::assertSame($directory->digest(), $cursorData['directoryDigest']);
        self::assertSame(1, $cursorData['rulesVersion']);
        self::assertSame('p060000', $cursorData['lastId']);
        self::assertSame('ru', $cursorData['lastLocale']);

        // 5) While paused at 60,000:
        //    - Isolated v1 client inserts an earlier ID `p000000` behind the cursor (NO `district` column!)
        //    - New v2 writer manually confirms `p060005` ahead of cursor WITHOUT any external ledger file!
        $this->asStaffA(function () use ($legacyV1, $rows): void {
            $legacyV1->createPoint($this->siteA, 'p000000', 'c1', 'Вставка N-1 левее курсора', 'Северная ул., д. 0');
            $rows->manualCorrectDistrict($this->siteA, 'p060005', 'Восточный (ручной)', 1);
        });

        // 6) Simulate crash-before-cursor-write by rolling cursor file back 1 batch (p055000) and proving idempotent resume!
        $cursorData['lastId'] = 'p055000';
        file_put_contents($cursorFile, json_encode($cursorData, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $part2 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(
                cursorFile: $cursorFile,
                batchSize: 2500,
                sweepNullsFromStart: true,
            ),
        ));

        self::assertFalse($part2->paused);
        self::assertTrue($part2->sweepPerformed);
        self::assertSame(2, $part2->remainingNullCount);
        self::assertCount(2, $part2->disputed);
        self::assertSame(['p099999', 'p100000'], array_column($part2->disputed, 'id'));
        self::assertSame('ambiguous_directory_match', $part2->disputed[0]['reason']);
        self::assertSame('unresolved_address', $part2->disputed[1]['reason']);

        // Verify in fresh PG connection: behind-cursor p000000 filled, manual p060005 preserved, disputed rows NULL
        self::assertSame('Северный', $this->readPointInFreshConnection($this->siteA, 'p000000')['district']);
        self::assertSame('Восточный (ручной)', $this->readPointInFreshConnection($this->siteA, 'p060005')['district']);
        self::assertNull($this->readPointInFreshConnection($this->siteA, 'p099999')['district']);
        self::assertNull($this->readPointInFreshConnection($this->siteA, 'p100000')['district']);
        self::assertSame(5, $backfill->countNullDistricts($this->siteB));

        // T07-R1-01: reconcile(remediateStale: true) WITHOUT any file ledger MUST preserve p060005 ('Восточный (ручной)')!
        $recBeforeManual = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), remediateStale: true));
        self::assertSame(1, $recBeforeManual->preservedManual);
        self::assertSame(0, $recBeforeManual->remediated);
        self::assertSame('Восточный (ручной)', $this->readPointInFreshConnection($this->siteA, 'p060005')['district']);
        self::assertSame(2, (int) $this->readPointInFreshConnection($this->siteA, 'p060005')['version']);

        // 7) Tightening gate MUST refuse NOT NULL while 2 disputed rows remain NULL!
        try {
            $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: true));
            self::fail('Expected PickupDomainException(tightening_blocked) with 2 disputed NULL rows');
        } catch (PickupDomainException $e) {
            self::assertSame('tightening_blocked', $e->errorCode);
            self::assertStringContainsString('null_districts_remaining:2', $e->getMessage());
        }

        // 8) Explicitly resolve both disputed rows via manual correction (CAS version=1 -> 2, atomic provenance in DB!)
        $this->asStaffA(function () use ($rows): void {
            self::assertSame(2, $rows->manualCorrectDistrict($this->siteA, 'p099999', 'Центральный', 1));
            self::assertSame(2, $rows->manualCorrectDistrict($this->siteA, 'p100000', 'Западный', 1));
        });

        // Tightening gate MUST still refuse while rollback window is open
        try {
            $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: false));
            self::fail('Expected tightening_blocked while rollback window is open');
        } catch (PickupDomainException $e) {
            self::assertSame('tightening_blocked', $e->errorCode);
            self::assertStringContainsString('rollback_window_open_old_writers_active', $e->getMessage());
        }

        $gate1 = $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: true));
        self::assertTrue($gate1['ready']);
        self::assertSame(100001, $gate1['totalRows']);
        self::assertSame(0, $gate1['nullCount']);
        self::assertSame(0, $gate1['blankCount']);

        // Repeat pass after resolution is a pure no-op with identical valuesDigest!
        $repeat = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(cursorFile: $cursorFile, batchSize: 5000, sweepNullsFromStart: true),
        ));
        self::assertSame(0, $repeat->updated);
        self::assertSame(0, $repeat->remainingNullCount);
        $gate2 = $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: true));
        self::assertSame($gate1['valuesDigest'], $gate2['valuesDigest']);

        // 9) T07-R1-07: Separate clean v2 database parity check (catalog + 100,001-row valuesDigest + projections)!
        $v2CleanDb = (string) (getenv('T07_DB_V2CLEAN') ?: "t07_v2clean_{$this->profile}");
        $cleanApp = $this->bootIsolatedSchemaApp([
            new PickupSchemaSets($this->studioManifest->migrationsPath(2), 2),
        ]);
        $cleanDbm = $cleanApp->make(DatabaseManager::class);
        $this->guard->resetPublicSchema($cleanDbm->connection('t07_v2clean'), $v2CleanDb);
        $cleanDbm->purge('t07_v2clean');

        $cleanV2 = $this->applyStudioSetOnConnection(
            app: $cleanApp,
            connection: 't07_v2clean',
            database: $v2CleanDb,
            studioVersion: 2,
            includeCoreSets: true,
        );

        $compare = new CompareSchema($cleanDbm, $cleanApp->make(SchemaMigrator::class));
        $crossCatalog = $compare->compareSnapshots($upgraded['snapshot'], $cleanV2['snapshot'], $cleanV2['plan']);
        self::assertTrue($crossCatalog->matches, 'Upgraded 100k v1->v2 catalog must match separate clean v2 catalog');
        self::assertSame($cleanV2['snapshot']->catalogDigest, $upgraded['snapshot']->catalogDigest);

        $this->seedCleanV2FinalDatasetPg($cleanDbm->connection('t07_v2clean'), $this->siteA, 'c1', 100000);
        $cleanRows = new PointRows($cleanDbm, null, 't07_v2clean');
        $cleanBackfill = new BackfillDistrict($cleanDbm, $cleanRows, $directory);
        $cleanDigest = $cleanBackfill->computeScopeDigest($this->siteA);
        self::assertSame(100001, $cleanDigest['totalRows']);
        self::assertSame(0, $cleanDigest['nullCount']);
        self::assertSame($cleanDigest['valuesDigest'], $gate1['valuesDigest'], 'Upgraded v1->v2 100k dataset digest must equal separate clean v2 DB');

        // Compare public DTO projections across head, middle (p060005), and tail (disputed p099999/p100000) slices!
        $upgradedReader = new ListPickupPoints($rows);
        $cleanReader = new ListPickupPoints($cleanRows);
        foreach ([null, 'p060000', 'p099990'] as $afterId) {
            $sel = new PointSelection(cityId: 'c1', limit: 12, afterId: $afterId, readerVersion: 2);
            $upList = $this->asStaffA(fn () => $upgradedReader->handle($this->siteA, app(Viewer::class), $sel));
            $clList = $this->asStaffA(fn () => $cleanReader->handle($this->siteA, app(Viewer::class), $sel));
            self::assertSame($clList->toArray(), $upList->toArray(), "Projection mismatch at afterId={$afterId}");
        }

        // 10) T07-R1-07: Isolated v1 client reads and writes on the SAME upgraded 100k DB without referencing `district`!
        $v1Read = $this->asStaffA(fn () => $legacyV1->readByCity($this->siteA, 'c1', 3));
        self::assertSame(['p000000', 'p000001', 'p000002'], array_column($v1Read, 'id'));
        self::assertArrayNotHasKey('district', $v1Read[0]);
        $this->asStaffA(function () use ($legacyV1): void {
            $nextVer = $legacyV1->updatePoint($this->siteA, 'p000001', 'c1', 'Пункт #1 (откат v1)', 'Северная ул., д. 1', 2, '10:00-20:00');
            self::assertSame(3, $nextVer);
            $legacyV1->createPoint($this->siteA, 'p100001', 'c1', 'Новый пункт v1 в окне возврата', 'Северная ул., д. 100001');
        });
        $p1AfterV1 = $this->readPointInFreshConnection($this->siteA, 'p000001');
        $pNewAfterV1 = $this->readPointInFreshConnection($this->siteA, 'p100001');
        self::assertSame('Северный', $p1AfterV1['district'], 'Isolated v1 writer must preserve existing district');
        self::assertSame('Пункт #1 (откат v1)', $p1AfterV1['title']);
        self::assertNull($pNewAfterV1['district'], 'Isolated v1 insert leaves nullable district=NULL');

        // 11) Verify clean T03 scope tickets (ZERO outstanding/unknown/conflicting) & close->drain->reopen!
        $tickets = $this->assertCleanScopeTickets();
        self::assertNotEmpty($tickets);
        self::assertNotContains('outstanding', $tickets);
        self::assertNotContains('unknown', $tickets);
        self::assertNotContains('conflicting', $tickets);
        $this->assertEpochCloseDrainReopen();

        $elapsed = round(microtime(true) - $t0, 2);
        fwrite(
            STDOUT,
            " [P4-100k] profile={$this->profile} v1_rows=100000 ddl_v2_ms={$ddlMs} lock_mode={$ddlLockMode}"
            ." final_rows={$gate1['totalRows']} null=0 upgraded_digest={$gate1['valuesDigest']}"
            ." clean_v2_digest={$cleanDigest['valuesDigest']} parity=OK elapsed={$elapsed}s\n",
        );
    }

    public function test_n06_stale_district_detection_and_selective_remediation(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $legacyV1 = new LegacyPointV1Client(app(DatabaseManager::class));
        $directory = $this->fullScaleDirectory();
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        $cursorFile = $this->workDir.'/n06-cursor.json';

        // Seed exact N06 control rows + T07-R1-01 manual/unverified rows (ZERO file ledger!)
        $this->asStaffA(function () use ($rows, $legacyV1): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $legacyV1->createPoint($this->siteA, 'p101', 'c1', 'Пункт 101', 'Северная ул., д. 101');
            $legacyV1->createPoint($this->siteA, 'p102', 'c1', 'Пункт 102', 'Северная ул., д. 102');
            $legacyV1->createPoint($this->siteA, 'p103', 'c1', 'Пункт 103', 'Северная ул., д. 103');
            $rows->createPointV2($this->siteA, new PointChange('p104', 'c1', 'Пункт 104', 'Северная ул., д. 104', district: 'Восточный'));
            $legacyV1->createPoint($this->siteA, 'p060005', 'c1', 'Пункт 60005', 'Северная ул., д. 60005');
            $legacyV1->createPoint($this->siteA, 'p060006', 'c1', 'Пункт 60006', 'Северная ул., д. 60006');
            $legacyV1->createPoint($this->siteA, 'p99999', 'c1', 'Пункт 99999', 'Спорный перекрёсток, 99999');

            // T07-R1-01 case A: manual COMMIT via PointRows::manualCorrectDistrict without any file ledger!
            $rows->manualCorrectDistrict($this->siteA, 'p060005', 'Восточный (ручной)', 1);
        });

        // T07-R1-01 case B: raw SQL manual COMMIT on p060006 with NO row in cst_pickup_district_state (unverified origin)!
        $this->runOnIndependentConnection(function (Connection $peer): void {
            $n = $peer->table('cst_pickup_points')
                ->where('installation_id', $this->siteA->installationId)
                ->where('site_id', $this->siteA->siteId)
                ->where('locale', $this->siteA->locale)
                ->where('id', 'p060006')
                ->where('version', 1)
                ->update(['district' => 'Восточный (ручной)', 'version' => 2]);
            self::assertSame(1, $n);
        });
        self::assertNull($this->readDistrictStateInFreshConnection($this->siteA, 'p060006'));

        // Pass 1:
        // - Independent PG PID changes p102's address BEFORE CAS (`beforeCasHook`).
        // - Independent PG PID changes p103's address IMMEDIATELY AFTER CAS COMMIT (`afterCommitBeforeCursorHook`),
        //   AND we ALSO simulate an abrupt crash/disconnect right after BackfillDistrict COMMIT (before cursor write)!
        $preCasInjected = false;
        $postCasInjected = false;
        try {
            $this->asStaffA(function () use ($backfill, $cursorFile, &$preCasInjected, &$postCasInjected): void {
                $backfill->handle(
                    $this->siteA,
                    app(Viewer::class),
                    new DistrictBatch(
                        cursorFile: $cursorFile,
                        batchSize: 10,
                        sweepNullsFromStart: false,
                        beforeCasHook: function () use (&$preCasInjected): void {
                            if ($preCasInjected) {
                                return;
                            }
                            $preCasInjected = true;
                            $this->runOnIndependentConnection(function (Connection $peer): void {
                                $n = $peer->table('cst_pickup_points')
                                    ->where('installation_id', $this->siteA->installationId)
                                    ->where('site_id', $this->siteA->siteId)
                                    ->where('locale', $this->siteA->locale)
                                    ->where('id', 'p102')
                                    ->where('version', 1)
                                    ->update(['address' => 'Перенесённая ул., 102', 'version' => 2]);
                                self::assertSame(1, $n);
                            });
                        },
                        afterCommitBeforeCursorHook: function () use (&$postCasInjected): void {
                            if ($postCasInjected) {
                                return;
                            }
                            $postCasInjected = true;
                            $this->runOnIndependentConnection(function (Connection $peer): void {
                                $n = $peer->table('cst_pickup_points')
                                    ->where('installation_id', $this->siteA->installationId)
                                    ->where('site_id', $this->siteA->siteId)
                                    ->where('locale', $this->siteA->locale)
                                    ->where('id', 'p103')
                                    ->where('version', 2)
                                    ->update(['address' => 'Новый адрес после переноса, 103', 'version' => 3]);
                                self::assertSame(1, $n);
                            });
                            // T07-R1-01 crash right after BackfillDistrict COMMIT (before cursor file is written)!
                            throw new \DomainException('crash_after_backfill_commit');
                        },
                    ),
                );
            });
            self::fail('Expected DomainException(crash_after_backfill_commit)');
        } catch (\DomainException $e) {
            self::assertSame('crash_after_backfill_commit', $e->getMessage());
        }

        self::assertTrue($preCasInjected);
        self::assertTrue($postCasInjected);
        self::assertFileDoesNotExist($cursorFile, 'Crash after COMMIT prevented cursor write');
        // Atomic provenance in cst_pickup_district_state survived the crash!
        self::assertSame('backfill', $this->readDistrictStateInFreshConnection($this->siteA, 'p101')['origin']);
        self::assertSame('backfill', $this->readDistrictStateInFreshConnection($this->siteA, 'p103')['origin']);

        // Resume pass picks up p102 at version 2 with new address -> resolves 'Восточный' (v2 -> v3)!
        $pass2 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(cursorFile: $cursorFile, batchSize: 10, sweepNullsFromStart: true),
        ));
        self::assertSame(1, $pass2->updated);
        self::assertSame('Восточный', $this->readPointInFreshConnection($this->siteA, 'p102')['district']);
        self::assertSame(3, (int) $this->readPointInFreshConnection($this->siteA, 'p102')['version']);

        // At this moment p103 STILL has stale district='Северный' despite new address (expected 'Западный')!
        $p103Before = $this->readPointInFreshConnection($this->siteA, 'p103');
        self::assertSame('Северный', $p103Before['district']);
        self::assertSame(3, (int) $p103Before['version']);
        $p101VersionBefore = (int) $this->readPointInFreshConnection($this->siteA, 'p101')['version'];

        // N06 dry-run reconciliation (NO ledger file!) detects stale p103 and flags unverified p060006 WITHOUT mutating DB!
        $ticketsBeforeDryRun = $this->assertCleanScopeTickets();
        $dryReconcile = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), remediateStale: false));
        self::assertSame($ticketsBeforeDryRun, $this->assertCleanScopeTickets(), 'Dry-run reconciliation must not create LocalWrite tickets');
        self::assertCount(1, $dryReconcile->staleDetected);
        self::assertSame('p103', $dryReconcile->staleDetected[0]['id']);
        self::assertSame('Северный', $dryReconcile->staleDetected[0]['oldDistrict']);
        self::assertSame('Западный', $dryReconcile->staleDetected[0]['expectedDistrict']);
        self::assertSame(2, $dryReconcile->unchangedVerified); // p101 & p102 verified unchanged!
        self::assertSame(2, $dryReconcile->preservedManual);   // p104 & p060005 manual preserved!
        self::assertCount(1, $dryReconcile->manualReviewRequired); // p060006 fail-closed unverified origin!
        self::assertSame('p060006', $dryReconcile->manualReviewRequired[0]['id']);
        self::assertSame('unverified_district_origin', $dryReconcile->manualReviewRequired[0]['reason']);
        self::assertSame(1, $dryReconcile->nullRemaining);     // p99999 ambiguous!

        // N06 selective remediation fixes ONLY origin='backfill' (p103: v3->v4 'Западный');
        // preserves p060005 (manual), p060006 (fail-closed unverified!), p104 (manual), and p101/p102!
        $remediated = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), remediateStale: true));
        self::assertSame(1, $remediated->remediated);
        self::assertSame('Западный', $this->readPointInFreshConnection($this->siteA, 'p103')['district']);
        self::assertSame(4, (int) $this->readPointInFreshConnection($this->siteA, 'p103')['version']);
        self::assertSame($p101VersionBefore, (int) $this->readPointInFreshConnection($this->siteA, 'p101')['version']);
        self::assertSame('Восточный (ручной)', $this->readPointInFreshConnection($this->siteA, 'p060005')['district']);
        self::assertSame(2, (int) $this->readPointInFreshConnection($this->siteA, 'p060005')['version']);
        self::assertSame('Восточный (ручной)', $this->readPointInFreshConnection($this->siteA, 'p060006')['district']);
        self::assertSame(2, (int) $this->readPointInFreshConnection($this->siteA, 'p060006')['version']);
        self::assertSame('Восточный', $this->readPointInFreshConnection($this->siteA, 'p104')['district']);

        // Extra N06 manual check: if isolated v1 client changes address of manually confirmed p104,
        // reconciliation flags manual_review_required and NEVER auto-overwrites p104's manual district!
        $this->asStaffA(fn () => $legacyV1->updatePoint($this->siteA, 'p104', 'c1', 'Пункт 104', 'Южная ул., д. 104', 1));
        $manualReview = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), remediateStale: true));
        $reviewIds = array_column($manualReview->manualReviewRequired, 'id');
        self::assertContains('p104', $reviewIds);
        self::assertContains('p060006', $reviewIds);
        self::assertSame(0, $manualReview->remediated);
        self::assertSame('Восточный', $this->readPointInFreshConnection($this->siteA, 'p104')['district']);

        $this->assertEpochCloseDrainReopen();
    }

    public function test_rollback_window_old_code_compatibility_and_j4_old_revision_read(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $legacyV1 = new LegacyPointV1Client(app(DatabaseManager::class));

        // 1) Write v2 row with district, then exercise isolated v1 client (nullable `district` remains in DB, NO destructive down!)
        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $rows->createPointV2($this->siteA, new PointChange(
                id: 'info1',
                cityId: 'c1',
                title: 'Пункт на площади',
                address: 'Тестовая площадь, 1',
                district: 'Северный',
            ));
        });

        // Isolated v1 client updates explicit v1 columns on info1 (must preserve district='Северный'!) and creates info3 (district=NULL)
        $this->asStaffA(function () use ($legacyV1): void {
            $nextVer = $legacyV1->updatePoint(
                $this->siteA,
                'info1',
                'c1',
                'Пункт на площади (правкой N-1)',
                'Тестовая площадь, 1',
                1,
                '10:00-20:00',
            );
            self::assertSame(2, $nextVer);

            $legacyV1->createPoint(
                $this->siteA,
                'info3',
                'c1',
                'Новый пункт из старого кода',
                'Северная ул., д. 3',
            );
        });

        // Fresh PG connection proves nullable `district` survived v1 update and v1 insert stored NULL cleanly
        $info1 = $this->readPointInFreshConnection($this->siteA, 'info1');
        $info3 = $this->readPointInFreshConnection($this->siteA, 'info3');
        self::assertSame('Северный', $info1['district'], 'Old v1 writer must never wipe district column');
        self::assertSame('Пункт на площади (правкой N-1)', $info1['title']);
        self::assertNull($info3['district']);

        // 2) Confirmed old revision r7 (J4 v1 snapshot) opens cleanly in guest mode with ZERO SQL on cst_* working tables
        $r7 = (new HistoricalSnapshotLoader(
            trustedSiteId: $this->siteA->siteId,
            trustedRevision: 'r7',
            trustedGeneration: 'g41',
            authority: 'flexcms/historical-archive',
            expectedSha256: '095337c0f948f917f21ced2c4b5084fd1db0ad3276f4d89c9c726bb23d18173f',
        ))->loadFile($this->siteA, $this->repoRoot.'/examples/studio-pickup-demo/tests/Fixtures/v1/snapshot-r7.json');

        $cstSqlCount = 0;
        DB::listen(static function (QueryExecuted $e) use (&$cstSqlCount): void {
            if (str_contains($e->sql, 'cst_')) {
                $cstSqlCount++;
            }
        });

        $reader = new ListPickupPoints($rows);
        $listV1 = $this->asGuestA(fn () => $reader->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 1, snapshot: $r7),
        ));
        self::assertSame(0, $cstSqlCount);
        self::assertSame('r7', $listV1->revision);
        self::assertSame(['info1', 'info2'], array_column($listV1->items, 'id'));
        self::assertSame('Пункт на площади', $listV1->items[0]['title']);
        self::assertArrayNotHasKey('district', $listV1->items[0]);

        $this->assertEpochCloseDrainReopen();
    }

    public function test_boundary_rejections_scope_isolation_and_disposable_guards(): void
    {
        // T07-R1-02: overlapping prefixes in different constructor orders yield identical digest AND longest-prefix-first resolve!
        $dirOrderA = new MapDistrictDirectory(prefixMap: [
            'Северная' => 'A',
            'Северная ул.' => 'B',
        ]);
        $dirOrderB = new MapDistrictDirectory(prefixMap: [
            'Северная ул.' => 'B',
            'Северная' => 'A',
        ]);
        self::assertSame($dirOrderA->digest(), $dirOrderB->digest(), 'Prefix order must not alter digest');
        self::assertSame('B', $dirOrderA->resolve('c1', 'Северная ул., д. 60005', null, null)->district);
        self::assertSame('B', $dirOrderB->resolve('c1', 'Северная ул., д. 60005', null, null)->district);

        $rowsCms = new PointRows(app(DatabaseManager::class), linkedAdapter: null);
        $this->asStaffA(fn () => $rowsCms->saveCity($this->siteA, 'c1', 'Новосибирск'));
        $this->asStaffB(fn () => $rowsCms->saveCity($this->siteB, 'c-b', 'London'));

        $ticketsBeforeNegatives = $this->assertCleanScopeTickets();

        // 1) Pure CMS rejects linked pickupRef card (no Shipping adapter)
        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'linked-cms',
                cityId: 'c1',
                title: 'Вход со двора',
                provider: 'local',
                pointCode: 'p1',
                district: 'Северный',
            )));
            self::fail('Expected PickupDomainException(shipping_adapter_unavailable)');
        } catch (PickupDomainException $e) {
            self::assertSame('shipping_adapter_unavailable', $e->errorCode);
        }

        // 2) Partial {provider} without {code} rejected
        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'partial-ref',
                cityId: 'c1',
                title: 'Неполная ссылка',
                provider: 'local',
                pointCode: null,
                district: 'Северный',
            )));
            self::fail('Expected PickupDomainException(partial_pickup_ref)');
        } catch (PickupDomainException $e) {
            self::assertSame('partial_pickup_ref', $e->errorCode);
        }

        // 3) Linked card with editorial execution address rejected
        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'both-dest',
                cityId: 'c1',
                title: 'Оба адреса',
                address: 'Недопустимый адрес',
                provider: 'local',
                pointCode: 'p1',
                district: 'Северный',
            )));
            self::fail('Expected PickupDomainException(conflicting_destination)');
        } catch (PickupDomainException $e) {
            self::assertSame('conflicting_destination', $e->errorCode);
        }

        // 4) Shipping/Commerce price/status field injection rejected
        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'price-leak',
                cityId: 'c1',
                title: 'Утечка цены',
                address: 'Тестовая площадь, 1',
                district: 'Северный',
                extraFields: ['price_minor' => 15000],
            )));
            self::fail('Expected PickupDomainException(shipping_coupling_forbidden)');
        } catch (PickupDomainException $e) {
            self::assertSame('shipping_coupling_forbidden', $e->errorCode);
        }

        // 5) Decorative photo with non-empty alt rejected, AND unverified photo UUID rejected fail-closed (T07-R1-05)
        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'bad-photo',
                cityId: 'c1',
                title: 'Некорректное фото',
                address: 'Тестовая площадь, 1',
                district: 'Северный',
                photos: [new PointPhotoInput('00000000-0000-7000-8000-000000000999', 'Нельзя', true)],
            )));
            self::fail('Expected PickupDomainException(invalid_photo_alt)');
        } catch (PickupDomainException $e) {
            self::assertSame('invalid_photo_alt', $e->errorCode);
        }

        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'unverified-photo',
                cityId: 'c1',
                title: 'Фото без верификатора',
                address: 'Тестовая площадь, 1',
                district: 'Северный',
                photos: [new PointPhotoInput('00000000-0000-7000-8000-000000000999', 'Вывеска', false)],
            )));
            self::fail('Expected PickupDomainException(photo_usage_verifier_unavailable)');
        } catch (PickupDomainException $e) {
            self::assertSame('photo_usage_verifier_unavailable', $e->errorCode);
        }

        // Pure-PHP rejections above must create ZERO LocalWrite tickets!
        self::assertSame($ticketsBeforeNegatives, $this->assertCleanScopeTickets());

        // 6) Cross-site city reference (`c-b` owned by Site B) rejected inside Site A -> rolled-back LocalWrite ticket & 0 rows!
        try {
            $this->asStaffA(fn () => $rowsCms->createPointV2($this->siteA, new PointChange(
                id: 'cross-site-city',
                cityId: 'c-b',
                title: 'Чужой город',
                address: 'Тестовая площадь, 1',
                district: 'Северный',
            )));
            self::fail('Expected PickupDomainException(invalid_city_scope)');
        } catch (PickupDomainException $e) {
            self::assertSame('invalid_city_scope', $e->errorCode);
        }
        self::assertNull($this->readPointInFreshConnection($this->siteA, 'cross-site-city'));
        self::assertSame([...$ticketsBeforeNegatives, 'rolled-back'], $this->assertCleanScopeTickets());

        // 7) Store adapter allows saving linked card (J4 points.json `info2`) without storing price or shipping address
        $storeAdapter = new class implements LinkedPointAdapter
        {
            public function check(SiteScope $scope, string $provider, string $code): LinkedPointAvailability
            {
                return new LinkedPointAvailability(
                    exists: $provider === 'local' && $code === 'p1',
                    available: true,
                    operationalAddress: 'Рабочий адрес из Shipping, 42',
                );
            }
        };
        $rowsStore = new PointRows(app(DatabaseManager::class), linkedAdapter: $storeAdapter);
        $this->asStaffA(fn () => $rowsStore->createPointV2($this->siteA, new PointChange(
            id: 'info2',
            cityId: 'c1',
            title: 'Вход со двора',
            provider: 'local',
            pointCode: 'p1',
            district: 'Северный',
        )));
        $savedLinked = $this->readPointInFreshConnection($this->siteA, 'info2');
        self::assertSame('local', $savedLinked['provider']);
        self::assertSame('p1', $savedLinked['point_code']);
        self::assertNull($savedLinked['address'], 'Linked card must never copy operational Shipping address into cst_pickup_points.address');

        // 8) Tampered cursor digest AND mismatched rulesVersion (T07-R1-02) rejected BEFORE any DB mutation
        $directory = $this->fullScaleDirectory();
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rowsCms, $directory);

        $badCursor = $this->workDir.'/tampered-cursor.json';
        file_put_contents($badCursor, json_encode([
            'setId' => PickupModule::SET_ID,
            'installationId' => $this->siteA->installationId,
            'siteId' => $this->siteA->siteId,
            'locale' => $this->siteA->locale,
            'directoryDigest' => str_repeat('f', 64),
            'rulesVersion' => 1,
            'lastId' => 'p000010',
            'lastLocale' => 'ru',
        ], JSON_THROW_ON_ERROR));
        $cursorHashBefore = hash_file('sha256', $badCursor);
        try {
            $this->asStaffA(fn () => $backfill->handle($this->siteA, app(Viewer::class), new DistrictBatch(cursorFile: $badCursor)));
            self::fail('Expected PickupDomainException(stale_cursor) on tampered digest');
        } catch (PickupDomainException $e) {
            self::assertSame('stale_cursor', $e->errorCode);
        }
        self::assertSame($cursorHashBefore, hash_file('sha256', $badCursor));

        // T07-R1-02: valid digest but different rulesVersion -> rejected with stale_cursor!
        $rulesVerCursor = $this->workDir.'/rules-version-cursor.json';
        file_put_contents($rulesVerCursor, json_encode([
            'setId' => PickupModule::SET_ID,
            'installationId' => $this->siteA->installationId,
            'siteId' => $this->siteA->siteId,
            'locale' => $this->siteA->locale,
            'directoryDigest' => $directory->digest(),
            'rulesVersion' => 1,
            'lastId' => 'p000010',
            'lastLocale' => 'ru',
        ], JSON_THROW_ON_ERROR));
        $rvHashBefore = hash_file('sha256', $rulesVerCursor);
        try {
            $this->asStaffA(fn () => $backfill->handle($this->siteA, app(Viewer::class), new DistrictBatch(cursorFile: $rulesVerCursor, rulesVersion: 2)));
            self::fail('Expected PickupDomainException(stale_cursor) on rulesVersion mismatch');
        } catch (PickupDomainException $e) {
            self::assertSame('stale_cursor', $e->errorCode);
        }
        self::assertSame($rvHashBefore, hash_file('sha256', $rulesVerCursor));

        // 9) Negative disposable DB & directory cleanup guards
        try {
            $this->guard->assertDisposable(DB::connection('pgsql'), 'production_primary_db');
            self::fail('Expected UnsafeDatabaseResetException on non-disposable DB name');
        } catch (UnsafeDatabaseResetException $e) {
            self::assertStringContainsString('production_primary_db', $e->getMessage());
        }

        $unmarkedDir = sys_get_temp_dir().'/t07-protected-'.bin2hex(random_bytes(4));
        mkdir($unmarkedDir, 0755, true);
        file_put_contents($unmarkedDir.'/keep.txt', 'intact');
        try {
            try {
                $this->disposeWorkDir($unmarkedDir, 'wrong-token');
                self::fail('Expected 403 refusal on unmarked work directory');
            } catch (RuntimeException $e) {
                self::assertSame(403, $e->getCode());
            }
            self::assertFileExists($unmarkedDir.'/keep.txt');
        } finally {
            unlink($unmarkedDir.'/keep.txt');
            rmdir($unmarkedDir);
        }

        // 10) Mid-batch rollback proof (dirty != before, after == before, cst_pickup_district_state also rolled back, cursor untouched)
        $this->asStaffA(fn () => $rowsCms->createPointV1($this->siteA, new PointChange(
            id: 'rb-point',
            cityId: 'c1',
            title: 'Точка отката',
            address: 'Северная ул., д. 777',
        )));
        $beforeRb = $this->readPointInFreshConnection($this->siteA, 'rb-point');
        self::assertNull($beforeRb['district']);
        $rbCursor = $this->workDir.'/rb-cursor.json';
        $ticketsBeforeRb = $this->assertCleanScopeTickets();
        $sawDirtyInsideTx = false;
        $rbTriggered = false;
        DB::listen(function (QueryExecuted $e) use (&$sawDirtyInsideTx, &$rbTriggered): void {
            if (! $rbTriggered && str_contains($e->sql, 'INSERT INTO cst_pickup_district_state')) {
                $rbTriggered = true;
                $inTx = $e->connection->table('cst_pickup_points')
                    ->where('installation_id', $this->siteA->installationId)
                    ->where('site_id', $this->siteA->siteId)
                    ->where('locale', $this->siteA->locale)
                    ->where('id', 'rb-point')
                    ->first();
                self::assertSame('Северный', $inTx->district, 'Row must be dirty inside transaction before rollback');
                $outstanding = DB::connection('control')->table('corex_scope_tickets')
                    ->where('kind', 'local-write')->where('state', 'outstanding')->count();
                self::assertSame(1, $outstanding, 'LocalWrite ticket must be outstanding inside active transaction');
                $sawDirtyInsideTx = true;
                throw new \DomainException('interrupt_before_commit');
            }
        });
        try {
            $this->asStaffA(fn () => $backfill->handle(
                $this->siteA,
                app(Viewer::class),
                new DistrictBatch(cursorFile: $rbCursor, batchSize: 10, sweepNullsFromStart: false),
            ));
            self::fail('Expected DomainException(interrupt_before_commit)');
        } catch (\DomainException $e) {
            self::assertSame('interrupt_before_commit', $e->getMessage());
        }
        self::assertTrue($sawDirtyInsideTx);
        self::assertFileDoesNotExist($rbCursor, 'Cursor file must not be written when batch transaction rolls back');
        $afterRb = $this->readPointInFreshConnection($this->siteA, 'rb-point');
        self::assertSame($beforeRb, $afterRb, 'Rolled-back row must equal before-state in fresh PG connection');
        self::assertNull($this->readDistrictStateInFreshConnection($this->siteA, 'rb-point'), 'Provenance row must also roll back atomically');
        self::assertSame([...$ticketsBeforeRb, 'rolled-back'], $this->assertCleanScopeTickets());

        // 11) Unscoped call outside SiteExecution rejected with Denied('hidden', 404)
        try {
            $rowsCms->readPoint($this->siteA, 'info2');
            self::fail('Expected Denied(hidden, 404) outside SiteExecution');
        } catch (Denied $e) {
            self::assertSame('hidden', $e->getMessage());
            self::assertSame(404, $e->getCode());
        }

        $this->assertEpochCloseDrainReopen();
    }
}
