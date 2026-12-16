<?php

declare(strict_types=1);

namespace Tests\Feature;

use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\SchemaTool\CompileType;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use RuntimeException;
use Studio\Pickup\Commands\BackfillDistrict;
use Studio\Pickup\Commands\DistrictBatch;
use Studio\Pickup\Commands\MapDistrictDirectory;
use Studio\Pickup\Contracts\LinkedPointAdapter;
use Studio\Pickup\Contracts\LinkedPointAvailability;
use Studio\Pickup\Exceptions\PickupDomainException;
use Studio\Pickup\Internal\PointChange;
use Studio\Pickup\Internal\PointPhotoInput;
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
 * Target host verification suite for T07 (`vendor/bin/phpunit --filter PickupBackfillTest`).
 * Covers S, P (P4 part 2 at 100,000 rows), N, X (N06 stale district), B (rollback & J4 r7), and I.
 */
final class PickupBackfillTest extends PickupTestCase
{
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

    public function testFullScale100kBackfillPauseAt60kDisputedCorrectionAndCleanV2Parity(): void
    {
        $t0 = microtime(true);

        // 1) Prove Git PHP and Filament FormProposal yield identical lock, diff, migration, SQL, rules & views
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/schema.lock.json');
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

        // 2) Seed 100,000 rows on PG17 via generate_series (99,998 unambiguous + p099999 ambiguous + p100000 unresolved)
        // Also seed 5 rows on Site B to prove strict site/locale isolation!
        $this->seedBulkPointsPg($this->siteA, 'c1', 100000);
        $this->seedBulkPointsPg($this->siteB, 'c1', 5);

        $rows = new PointRows(app(DatabaseManager::class));
        $directory = $this->fullScaleDirectory();
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        $cursorFile = $this->workDir.'/p4-100k-cursor.json';
        $ledgerFile = $this->workDir.'/p4-100k-ledger.json';

        // 3) Run first pass stopping cleanly at 60,000 rows; verify cursor is written ONLY AFTER COMMIT!
        $commitSeenBeforeCursor = false;
        $cursorVerifiedAfterCommit = false;
        $part1 = $this->asStaffA(function () use ($backfill, $cursorFile, $ledgerFile, &$commitSeenBeforeCursor, &$cursorVerifiedAfterCommit) {
            return $backfill->handle(
                $this->siteA,
                app(Viewer::class),
                new DistrictBatch(
                    cursorFile: $cursorFile,
                    ledgerFile: $ledgerFile,
                    batchSize: 2500,
                    stopAfterProcessed: 60000,
                    afterCommitBeforeCursorHook: function (int $batchNum) use ($cursorFile, &$commitSeenBeforeCursor, &$cursorVerifiedAfterCommit): void {
                        if ($batchNum === 1) {
                            // Right after batch 1 COMMIT, cursor file must NOT yet have batch 1's lastId (file doesn't exist yet!)
                            self::assertFileDoesNotExist($cursorFile, 'Cursor file must not be written before COMMIT completes');
                            // Confirm batch 1 committed row is already visible in an independent PG connection/PID!
                            $obs = $this->readPointInFreshConnection($this->siteA, 'p000001');
                            self::assertNotNull($obs);
                            self::assertSame('Северный', $obs['district']);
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
        self::assertSame('p060000', $cursorData['lastId']);
        self::assertSame('ru', $cursorData['lastLocale']);

        // 4) While paused at 60,000:
        //    - Old N-1 writer inserts an earlier ID `p000000` behind the cursor
        //    - New v2 writer manually confirms `p060005` ahead of cursor (must NOT be overwritten on resume!)
        $this->asStaffA(function () use ($rows): void {
            $rows->createPointV1($this->siteA, new PointChange(
                id: 'p000000',
                cityId: 'c1',
                title: 'Вставка N-1 левее курсора',
                address: 'Северная ул., д. 0',
            ));
            $rows->manualCorrectDistrict($this->siteA, 'p060005', 'Восточный (ручной)', 1);
        });

        // 5) Simulate crash-before-cursor-write by rolling cursor file back 1 batch (p055000) and proving idempotent resume!
        $cursorData['lastId'] = 'p055000';
        file_put_contents($cursorFile, json_encode($cursorData, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $part2 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(
                cursorFile: $cursorFile,
                ledgerFile: $ledgerFile,
                batchSize: 2500,
                sweepNullsFromStart: true,
            ),
        ));

        self::assertFalse($part2->paused);
        self::assertTrue($part2->sweepPerformed);
        // Remaining NULLs must be EXACTLY the two disputed rows: p099999 and p100000!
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

        // Site B's 5 rows must remain 100% untouched (all NULL)!
        self::assertSame(5, $backfill->countNullDistricts($this->siteB));

        // 6) Tightening gate MUST refuse NOT NULL while 2 disputed rows remain NULL!
        try {
            $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: true));
            self::fail('Expected PickupDomainException(tightening_blocked) with 2 disputed NULL rows');
        } catch (PickupDomainException $e) {
            self::assertSame('tightening_blocked', $e->errorCode);
            self::assertStringContainsString('null_districts_remaining:2', $e->getMessage());
        }

        // 7) Explicitly resolve both disputed rows via manual correction (CAS version=1 -> 2)
        $this->asStaffA(function () use ($rows, $backfill, $ledgerFile): void {
            $v99 = $rows->manualCorrectDistrict($this->siteA, 'p099999', 'Центральный', 1);
            $v100 = $rows->manualCorrectDistrict($this->siteA, 'p100000', 'Западный', 1);
            self::assertSame(2, $v99);
            self::assertSame(2, $v100);
            $backfill->recordManualProvenance($this->siteA, $ledgerFile, 'p099999', 'Центральный', $v99, 'c1', 'Спорный перекрёсток, 99999', null, null);
            $backfill->recordManualProvenance($this->siteA, $ledgerFile, 'p100000', 'Западный', $v100, 'c1', 'Неизвестный проезд, 100000', null, null);
            $backfill->recordManualProvenance($this->siteA, $ledgerFile, 'p060005', 'Восточный (ручной)', 2, 'c1', 'Северная ул., д. 60005', null, null);
        });

        // Tightening gate MUST still refuse if old N-1 writers are NOT yet stopped (rollback window open)
        try {
            $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: false));
            self::fail('Expected tightening_blocked while rollback window is open');
        } catch (PickupDomainException $e) {
            self::assertSame('tightening_blocked', $e->errorCode);
            self::assertStringContainsString('rollback_window_open_old_writers_active', $e->getMessage());
        }

        // After resolving both + closing rollback window -> 0 NULLs, reproducible digest, tightening gate passes!
        $gate1 = $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: true));
        self::assertTrue($gate1['ready']);
        self::assertSame(100001, $gate1['totalRows']);
        self::assertSame(0, $gate1['nullCount']);
        self::assertSame(0, $gate1['blankCount']);

        // Repeat pass after resolution is a pure no-op with identical valuesDigest!
        $repeat = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(cursorFile: $cursorFile, ledgerFile: $ledgerFile, batchSize: 5000, sweepNullsFromStart: true),
        ));
        self::assertSame(0, $repeat->updated);
        self::assertSame(0, $repeat->remainingNullCount);
        $gate2 = $this->asStaffA(fn () => $backfill->assertReadyForTightening($this->siteA, app(Viewer::class), oldWritersStopped: true));
        self::assertSame($gate1['valuesDigest'], $gate2['valuesDigest']);

        // 8) Verify clean T03 scope tickets (ZERO outstanding/unknown/conflicting) & close->drain->reopen!
        $tickets = $this->assertCleanScopeTickets();
        self::assertNotEmpty($tickets);
        self::assertNotContains('outstanding', $tickets);
        self::assertNotContains('unknown', $tickets);
        self::assertNotContains('conflicting', $tickets);
        $this->assertEpochCloseDrainReopen();

        $elapsed = round(microtime(true) - $t0, 2);
        fwrite(STDOUT, " [P4-100k] profile={$this->profile} rows={$gate1['totalRows']} null=0 digest={$gate1['valuesDigest']} elapsed={$elapsed}s\n");
    }

    public function testN06StaleDistrictDetectionAndSelectiveRemediation(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $directory = $this->fullScaleDirectory();
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rows, $directory);
        $cursorFile = $this->workDir.'/n06-cursor.json';
        $ledgerFile = $this->workDir.'/n06-ledger.json';

        // Seed exact N06 control rows (p101, p102, p103, p104, p99999)
        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $rows->createPointV1($this->siteA, new PointChange('p101', 'c1', 'Пункт 101', 'Северная ул., д. 101'));
            $rows->createPointV1($this->siteA, new PointChange('p102', 'c1', 'Пункт 102', 'Северная ул., д. 102'));
            $rows->createPointV1($this->siteA, new PointChange('p103', 'c1', 'Пункт 103', 'Северная ул., д. 103'));
            $rows->createPointV2($this->siteA, new PointChange('p104', 'c1', 'Пункт 104', 'Северная ул., д. 104', district: 'Восточный'));
            $rows->createPointV1($this->siteA, new PointChange('p99999', 'c1', 'Пункт 99999', 'Спорный перекрёсток, 99999'));
        });
        $backfill->recordManualProvenance($this->siteA, $ledgerFile, 'p104', 'Восточный', 1, 'c1', 'Северная ул., д. 104', null, null);

        // Pass 1: N-1 changes p102's address on an independent PG PID BEFORE CAS (`beforeCasHook`),
        // AND N-1 changes p103's address on an independent PG PID IMMEDIATELY AFTER CAS COMMIT (`afterCommitBeforeCursorHook`)!
        $preCasInjected = false;
        $postCasInjected = false;
        $pass1 = $this->asStaffA(function () use ($backfill, $cursorFile, $ledgerFile, &$preCasInjected, &$postCasInjected) {
            return $backfill->handle(
                $this->siteA,
                app(Viewer::class),
                new DistrictBatch(
                    cursorFile: $cursorFile,
                    ledgerFile: $ledgerFile,
                    batchSize: 10,
                    sweepNullsFromStart: false,
                    beforeCasHook: function () use (&$preCasInjected): void {
                        if ($preCasInjected) {
                            return;
                        }
                        $preCasInjected = true;
                        $this->runOnIndependentConnection(function (Connection $peer): void {
                            // p102: N-1 changes address h1 -> h2 BEFORE backfill CAS!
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
                            // p103: N-1 changes address h1 -> h2 RIGHT AFTER backfill CAS committed `Северный`!
                            $n = $peer->table('cst_pickup_points')
                                ->where('installation_id', $this->siteA->installationId)
                                ->where('site_id', $this->siteA->siteId)
                                ->where('locale', $this->siteA->locale)
                                ->where('id', 'p103')
                                ->where('version', 2)
                                ->update(['address' => 'Новый адрес после переноса, 103', 'version' => 3]);
                            self::assertSame(1, $n);
                        });
                    },
                ),
            );
        });

        self::assertTrue($preCasInjected);
        self::assertTrue($postCasInjected);
        // p101 and p103 updated in pass 1; p102 had CAS conflict (version 1 -> 2), p99999 ambiguous
        self::assertSame(2, $pass1->updated);
        self::assertSame(1, $pass1->conflicts);
        self::assertSame('p102', $pass1->conflictDetails[0]['id']);
        self::assertSame('concurrent_version_conflict', $pass1->conflictDetails[0]['outcome']);

        // Sweep pass picks up p102 at version 2 with new address -> resolves 'Восточный' (v2 -> v3)!
        $pass2 = $this->asStaffA(fn () => $backfill->handle(
            $this->siteA,
            app(Viewer::class),
            new DistrictBatch(cursorFile: $cursorFile, ledgerFile: $ledgerFile, batchSize: 10, sweepNullsFromStart: true),
        ));
        self::assertSame(1, $pass2->updated);
        self::assertSame('Восточный', $this->readPointInFreshConnection($this->siteA, 'p102')['district']);
        self::assertSame(3, (int) $this->readPointInFreshConnection($this->siteA, 'p102')['version']);

        // At this moment p103 STILL has stale district='Северный' despite new address 'Новый адрес после переноса, 103' (expected 'Западный')!
        $p103Before = $this->readPointInFreshConnection($this->siteA, 'p103');
        self::assertSame('Северный', $p103Before['district']);
        self::assertSame(3, (int) $p103Before['version']);
        $p101VersionBefore = (int) $this->readPointInFreshConnection($this->siteA, 'p101')['version'];

        // N06 dry-run reconciliation detects stale p103 WITHOUT mutating DB or losing progress on p101/p102/p104!
        $ticketsBeforeDryRun = $this->assertCleanScopeTickets();
        $dryReconcile = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), $ledgerFile, remediateStale: false));
        self::assertSame($ticketsBeforeDryRun, $this->assertCleanScopeTickets(), 'Dry-run reconciliation must not create LocalWrite tickets');
        self::assertCount(1, $dryReconcile->staleDetected);
        self::assertSame('p103', $dryReconcile->staleDetected[0]['id']);
        self::assertSame('Северный', $dryReconcile->staleDetected[0]['oldDistrict']);
        self::assertSame('Западный', $dryReconcile->staleDetected[0]['expectedDistrict']);
        self::assertSame(2, $dryReconcile->unchangedVerified); // p101 & p102 verified unchanged!
        self::assertSame(1, $dryReconcile->preservedManual);   // p104 manual preserved!
        self::assertSame(1, $dryReconcile->nullRemaining);     // p99999 ambiguous!

        // N06 selective remediation fixes ONLY p103 (version 3 -> 4, district -> 'Западный'), NEVER touching p101/p102/p104!
        $remediated = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), $ledgerFile, remediateStale: true));
        self::assertSame(1, $remediated->remediated);
        self::assertSame('Западный', $this->readPointInFreshConnection($this->siteA, 'p103')['district']);
        self::assertSame(4, (int) $this->readPointInFreshConnection($this->siteA, 'p103')['version']);
        // Progress on p101 was NOT lost (version untouched!)
        self::assertSame($p101VersionBefore, (int) $this->readPointInFreshConnection($this->siteA, 'p101')['version']);
        // Manual p104 untouched!
        self::assertSame('Восточный', $this->readPointInFreshConnection($this->siteA, 'p104')['district']);

        // Extra N06 manual check: if N-1 changes address of manually confirmed p104, reconciliation flags manual_review_required
        // and NEVER auto-deletes or auto-overwrites p104's manual district!
        $this->asStaffA(fn () => $rows->updatePointV1($this->siteA, new PointChange(
            id: 'p104',
            cityId: 'c1',
            title: 'Пункт 104',
            address: 'Южная ул., д. 104',
        ), 1));
        $manualReview = $this->asStaffA(fn () => $backfill->reconcile($this->siteA, app(Viewer::class), $ledgerFile, remediateStale: true));
        self::assertCount(1, $manualReview->manualReviewRequired);
        self::assertSame('p104', $manualReview->manualReviewRequired[0]['id']);
        self::assertSame('Восточный', $this->readPointInFreshConnection($this->siteA, 'p104')['district']);

        $this->assertEpochCloseDrainReopen();
    }

    public function testRollbackWindowOldCodeCompatibilityAndJ4OldRevisionRead(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));

        // 1) Write v2 row with district, then "roll back" application code to v1 (nullable `district` remains in DB, NO destructive down!)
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

        // Old v1 code updates explicit v1 columns on info1 (must preserve district='Северный'!) and creates new v1 row info3 (district=NULL)
        $this->asStaffA(function () use ($rows): void {
            $nextVer = $rows->updatePointV1($this->siteA, new PointChange(
                id: 'info1',
                cityId: 'c1',
                title: 'Пункт на площади (правкой N-1)',
                address: 'Тестовая площадь, 1',
                hoursText: '10:00-20:00',
            ), 1);
            self::assertSame(2, $nextVer);

            $rows->createPointV1($this->siteA, new PointChange(
                id: 'info3',
                cityId: 'c1',
                title: 'Новый пункт из старого кода',
                address: 'Северная ул., д. 3',
            ));
        });

        // Fresh PG connection proves nullable `district` survived v1 update and v1 insert stored NULL cleanly
        $info1 = $this->readPointInFreshConnection($this->siteA, 'info1');
        $info3 = $this->readPointInFreshConnection($this->siteA, 'info3');
        self::assertSame('Северный', $info1['district'], 'Old v1 writer must never wipe district column');
        self::assertSame('Пункт на площади (правкой N-1)', $info1['title']);
        self::assertNull($info3['district']);

        // 2) Old revision r7 (J4 v1 snapshot) opens cleanly in guest mode with ZERO SQL on cst_* working tables
        $r7 = RecordSnapshot::fromFixtureArray(
            $this->siteA,
            json_decode((string) file_get_contents($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/snapshot-r7.json'), true, flags: JSON_THROW_ON_ERROR),
        );

        $cstSqlCount = 0;
        DB::listen(static function (QueryExecuted $e) use (&$cstSqlCount): void {
            if (str_contains($e->sql, 'cst_')) {
                ++$cstSqlCount;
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
        self::assertSame('Пункт на площади', $listV1->items[0]['title']); // Snapshot isolated from live working table edit!
        self::assertArrayNotHasKey('district', $listV1->items[0]);

        $this->assertEpochCloseDrainReopen();
    }

    public function testBoundaryRejectionsScopeIsolationAndDisposableGuards(): void
    {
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

        // 5) Decorative photo with non-empty alt rejected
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

        // 8) Tampered cursor digest and foreign-site cursor rejected BEFORE any DB mutation
        $badCursor = $this->workDir.'/tampered-cursor.json';
        $badCursorPayload = json_encode([
            'setId' => PickupModule::SET_ID,
            'installationId' => $this->siteA->installationId,
            'siteId' => $this->siteA->siteId,
            'locale' => $this->siteA->locale,
            'directoryDigest' => str_repeat('f', 64),
            'rulesVersion' => 1,
            'lastId' => 'p000010',
            'lastLocale' => 'ru',
        ], JSON_THROW_ON_ERROR);
        file_put_contents($badCursor, $badCursorPayload);
        $cursorHashBefore = hash_file('sha256', $badCursor);
        $backfill = new BackfillDistrict(app(DatabaseManager::class), $rowsCms, $this->fullScaleDirectory());
        try {
            $this->asStaffA(fn () => $backfill->handle($this->siteA, app(Viewer::class), new DistrictBatch(cursorFile: $badCursor)));
            self::fail('Expected PickupDomainException(stale_cursor)');
        } catch (PickupDomainException $e) {
            self::assertSame('stale_cursor', $e->errorCode);
        }
        self::assertSame($cursorHashBefore, hash_file('sha256', $badCursor));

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

        // 10) Mid-batch rollback proof (dirty != before, after == before, cursor untouched, ticket rolled-back)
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
            if (! $rbTriggered && str_contains($e->sql, 'UPDATE cst_pickup_points AS p')) {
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
