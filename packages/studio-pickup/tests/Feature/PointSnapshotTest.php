<?php

declare(strict_types=1);

namespace Studio\Pickup\Tests\Feature;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Studio\Pickup\Contracts\LinkedPointAdapter;
use Studio\Pickup\Contracts\LinkedPointAvailability;
use Studio\Pickup\Internal\PointChange;
use Studio\Pickup\Internal\PointPhotoInput;
use Studio\Pickup\Internal\PointRows;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\ConfirmPointSnapshot;
use Studio\Pickup\Queries\ExpectedSourceDigest;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointSelection;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Studio\Pickup\Queries\RecordSnapshot;
use Studio\Pickup\Queries\SnapshotCheck;
use Tests\Feature\Pickup\PickupTestCase;

require_once dirname(__DIR__, 4).'/tests/Feature/Pickup/PickupTestCase.php';

final class PointSnapshotTest extends PickupTestCase
{
    public function testBatchedQueriesOn1And12And24PointsAndThreeRepeatedLists(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $prepare = new PreparePointSnapshot($rows, app(DatabaseManager::class));

        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            for ($i = 1; $i <= 24; ++$i) {
                $id = sprintf('pt%03d', $i);
                $rows->createPointV2($this->siteA, new PointChange(
                    id: $id,
                    cityId: 'c1',
                    title: "Пункт {$i}",
                    address: "Северная ул., д. {$i}",
                    hoursText: '09:00-21:00',
                    district: 'Северный',
                    photos: [
                        new PointPhotoInput(sprintf('00000000-0000-7000-8000-%012d', $i * 10 + 1), "Вход {$i}", false),
                        new PointPhotoInput(sprintf('00000000-0000-7000-8000-%012d', $i * 10 + 2), '', true),
                    ],
                ));
            }
        });

        $ticketsBeforeReads = $this->assertCleanScopeTickets();

        $sqlQueries = [];
        DB::listen(static function (QueryExecuted $e) use (&$sqlQueries): void {
            if (str_contains($e->sql, 'cst_')) {
                $sqlQueries[] = $e->sql;
            }
        });

        foreach ([1, 12, 24] as $limit) {
            $sqlQueries = [];
            $snapshot = $this->asStaffA(fn (): RecordSnapshot => $prepare->handle(
                $this->siteA,
                app(Viewer::class),
                new CollectionKey(cityId: 'c1', limit: $limit, schemaVersion: 2),
                revision: "r-{$limit}",
            ));

            self::assertCount($limit, $snapshot->items);
            self::assertCount(2, $snapshot->items[0]['photos']);
            // Expect exactly 3 cst_* queries: city + joined points + 1 batched photo query (NO N+1!)
            self::assertCount(3, $sqlQueries, "Expected batched query count=3 for limit={$limit}");
            $photoSql = $sqlQueries[2];
            self::assertStringContainsString('ANY(CAST(? AS varchar[]))', $photoSql);
            self::assertStringNotContainsString('IN (', strtoupper($photoSql));
        }

        // Three repeated lists produce identical deterministic sourceDigest
        $digests = [];
        for ($r = 0; $r < 3; ++$r) {
            $snap = $this->asStaffA(fn (): RecordSnapshot => $prepare->handle(
                $this->siteA,
                app(Viewer::class),
                new CollectionKey(cityId: 'c1', limit: 12, schemaVersion: 2),
            ));
            $digests[] = $snap->sourceDigest;
        }
        self::assertSame($digests[0], $digests[1]);
        self::assertSame($digests[1], $digests[2]);

        // Reads must never create LocalWrite tickets
        self::assertSame($ticketsBeforeReads, $this->assertCleanScopeTickets());
    }

    public function testConfirmDetectsCityRenameEarlierInsertAndPhotoReorderWithoutCreatingWriteTickets(): void
    {
        $rows = new PointRows(app(DatabaseManager::class));
        $prepare = new PreparePointSnapshot($rows, app(DatabaseManager::class));
        $confirm = new ConfirmPointSnapshot($rows, app(DatabaseManager::class));

        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $rows->saveCity($this->siteA, 'c2', 'Томск');
            $rows->createPointV2($this->siteA, new PointChange(
                id: 'p010',
                cityId: 'c1',
                title: 'Центральный',
                address: 'Северная ул., д. 10',
                district: 'Северный',
                photos: [
                    new PointPhotoInput('00000000-0000-7000-8000-000000000201', 'Фото 1', false),
                    new PointPhotoInput('00000000-0000-7000-8000-000000000202', 'Фото 2', false),
                ],
            ));
        });

        $key = new CollectionKey(cityId: 'c1', limit: 12, schemaVersion: 2);
        $snap1 = $this->asStaffA(fn () => $prepare->handle($this->siteA, app(Viewer::class), $key));

        $ticketsBeforeConfirm = $this->assertCleanScopeTickets();
        $ok = $this->asStaffA(fn () => $confirm->handle($this->siteA, app(Viewer::class), new ExpectedSourceDigest($key, $snap1->sourceDigest)));
        self::assertSame(SnapshotCheck::STATUS_UNCHANGED, $ok->status);
        self::assertSame($ticketsBeforeConfirm, $this->assertCleanScopeTickets());

        // 1) Inserting an earlier ID before p010 must trigger source_changed!
        $this->asStaffA(function () use ($rows): void {
            $rows->createPointV2($this->siteA, new PointChange(
                id: 'p001',
                cityId: 'c1',
                title: 'Ранний пункт',
                address: 'Северная ул., д. 1',
                district: 'Северный',
            ));
        });
        $afterEarlierInsert = $this->asStaffA(fn () => $confirm->handle($this->siteA, app(Viewer::class), new ExpectedSourceDigest($key, $snap1->sourceDigest)));
        self::assertSame(SnapshotCheck::STATUS_SOURCE_CHANGED, $afterEarlierInsert->status);

        // Re-prepare after insert
        $snap2 = $this->asStaffA(fn () => $prepare->handle($this->siteA, app(Viewer::class), $key));
        self::assertSame(['p001', 'p010'], array_column($snap2->items, 'id'));

        // 2) Renaming the city increments city.version -> source_changed!
        $this->asStaffA(fn () => $rows->saveCity($this->siteA, 'c1', 'Новосибирск (обл.)', 1));
        $afterCityRename = $this->asStaffA(fn () => $confirm->handle($this->siteA, app(Viewer::class), new ExpectedSourceDigest($key, $snap2->sourceDigest)));
        self::assertSame(SnapshotCheck::STATUS_SOURCE_CHANGED, $afterCityRename->status);

        // Re-prepare after city rename
        $snap3 = $this->asStaffA(fn () => $prepare->handle($this->siteA, app(Viewer::class), $key));

        // 3) Reordering photos increments point version -> source_changed!
        $this->asStaffA(function () use ($rows): void {
            $okWrite = $rows->writeIfCurrent($this->siteA, new PointChange(
                id: 'p010',
                cityId: 'c1',
                title: 'Центральный',
                address: 'Северная ул., д. 10',
                district: 'Северный',
                hasDistrict: true,
                photos: [
                    new PointPhotoInput('00000000-0000-7000-8000-000000000202', 'Фото 2', false),
                    new PointPhotoInput('00000000-0000-7000-8000-000000000201', 'Фото 1', false),
                ],
            ), 1);
            self::assertTrue($okWrite);
        });
        $afterPhotoReorder = $this->asStaffA(fn () => $confirm->handle($this->siteA, app(Viewer::class), new ExpectedSourceDigest($key, $snap3->sourceDigest)));
        self::assertSame(SnapshotCheck::STATUS_SOURCE_CHANGED, $afterPhotoReorder->status);

        // 4) Guest attempt on confirm returns denied cleanly
        $guestCheck = $this->asGuestA(fn () => $confirm->handle($this->siteA, Viewer::guest(), new ExpectedSourceDigest($key, $snap3->sourceDigest)));
        self::assertSame(SnapshotCheck::STATUS_DENIED, $guestCheck->status);

        $this->assertEpochCloseDrainReopen();
    }

    public function testGuestReadOfConfirmedOldSnapshotNeverTouchesWorkingTablesAndEnforcesClosedFields(): void
    {
        $fixturePath = $this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/snapshot-r7.json';
        $r7 = RecordSnapshot::fromFixtureArray(
            $this->siteA,
            json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR),
        );

        // Mutate live working table to prove guest read of r7 NEVER reads live working cards!
        $rows = new PointRows(app(DatabaseManager::class));
        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'ИЗМЕНЁННЫЙ ГОРОД');
            $rows->createPointV2($this->siteA, new PointChange(
                id: 'info1',
                cityId: 'c1',
                title: 'НЕОПУБЛИКОВАННЫЙ ЧЕРНОВИК',
                address: 'Черновая ул., 99',
                district: 'Черновой',
            ));
        });

        // Pure CMS reader (no LinkedPointAdapter)
        $cmsList = new ListPickupPoints($rows, null);
        $workingTableQueries = 0;
        DB::listen(static function (QueryExecuted $e) use (&$workingTableQueries): void {
            if (str_contains($e->sql, 'cst_')) {
                ++$workingTableQueries;
            }
        });

        $publicList = $this->asGuestA(fn () => $cmsList->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $r7, closedFields: ['hoursText']),
        ));

        self::assertSame(0, $workingTableQueries, 'Public guest read of confirmed snapshot must execute ZERO SQL queries against working cst_* tables');
        self::assertSame('r7', $publicList->revision);
        self::assertSame(1, $publicList->sourceSchemaVersion);
        self::assertNotContains('district', $publicList->projectedFields);
        self::assertNotContains('hoursText', $publicList->projectedFields);
        self::assertSame('Пункт на площади', $publicList->items[0]['title']);
        self::assertArrayNotHasKey('hoursText', $publicList->items[0]);
        self::assertSame('standalone', $publicList->items[0]['mode']);
        self::assertSame('linked', $publicList->items[1]['mode']);
        self::assertSame('adapter_unavailable', $publicList->items[1]['status']);
        self::assertFalse($publicList->items[1]['canSelect']);

        // Store adapter disabled point renders 'Самовывоз временно недоступен' without button or stale address
        $disabledAdapter = new class implements LinkedPointAdapter
        {
            public function check(SiteScope $scope, string $provider, string $code): LinkedPointAvailability
            {
                return new LinkedPointAvailability(exists: true, available: false, operationalAddress: null, reason: 'disabled');
            }
        };
        $storeList = new ListPickupPoints($rows, $disabledAdapter);
        $storeRes = $this->asGuestA(fn () => $storeList->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $r7),
        ));
        self::assertSame('temporarily_unavailable', $storeRes->items[1]['status']);
        self::assertSame(ListPickupPoints::UNAVAILABLE_MESSAGE, $storeRes->items[1]['message']);
        self::assertNull($storeRes->items[1]['address']);
        self::assertFalse($storeRes->items[1]['canSelect']);

        // Negative: guest without confirmed snapshot is rejected
        try {
            $this->asGuestA(fn () => $cmsList->handle($this->siteA, Viewer::guest(), new PointSelection(cityId: 'c1')));
            self::fail('Expected Denied(snapshot_required) for guest without snapshot');
        } catch (Denied $e) {
            self::assertSame('snapshot_required', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        // Negative: snapshot from site B rejected in site A context
        $foreignSnap = RecordSnapshot::fromFixtureArray(
            $this->siteB,
            json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR),
        );
        try {
            $this->asGuestA(fn () => $cmsList->handle($this->siteA, Viewer::guest(), new PointSelection(cityId: 'c1', snapshot: $foreignSnap)));
            self::fail('Expected Denied(hidden) for foreign-site snapshot');
        } catch (Denied $e) {
            self::assertSame('hidden', $e->getMessage());
            self::assertSame(404, $e->getCode());
        }
    }
}
