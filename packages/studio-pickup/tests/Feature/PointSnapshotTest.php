<?php

declare(strict_types=1);

namespace Studio\Pickup\Tests\Feature;

use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use FlexCMS\SchemaTool\CompileType;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Studio\Pickup\Contracts\LinkedPointAdapter;
use Studio\Pickup\Contracts\LinkedPointAvailability;
use Studio\Pickup\Contracts\PhotoUsageVerifier;
use Studio\Pickup\Exceptions\PickupDomainException;
use Studio\Pickup\Internal\PointChange;
use Studio\Pickup\Internal\PointPhotoInput;
use Studio\Pickup\Internal\PointRows;
use Studio\Pickup\PickupModule;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\ConfirmedSnapshot;
use Studio\Pickup\Queries\ConfirmPointSnapshot;
use Studio\Pickup\Queries\ExpectedSourceDigest;
use Studio\Pickup\Queries\HistoricalSnapshotLoader;
use Studio\Pickup\Queries\ListPickupPoints;
use Studio\Pickup\Queries\PointListViewAdapter;
use Studio\Pickup\Queries\PointSelection;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Studio\Pickup\Queries\RecordSnapshot;
use Studio\Pickup\Queries\SnapshotCheck;
use Studio\Pickup\Schema\FormProposal;
use Studio\Pickup\Schema\ProposalImporter;
use Studio\Pickup\Schema\SchemaSnapshot;
use Studio\Pickup\Types\PickupPointType;
use Tests\Feature\Pickup\PickupTestCase;

require_once dirname(__DIR__, 4).'/tests/Feature/Pickup/PickupTestCase.php';

final class PointSnapshotTest extends PickupTestCase
{
    /**
     * @param  array<string, list<string>>  $approvedBySiteLocale  "installationId|siteId|locale" => list of approved photo UUIDs
     */
    private function makePhotoVerifier(array $approvedBySiteLocale): PhotoUsageVerifier
    {
        return new class($approvedBySiteLocale) implements PhotoUsageVerifier
        {
            /** @param array<string, list<string>> $allowed */
            public function __construct(private array $allowed) {}

            public function isApproved(SiteScope $scope, string $fileRef): bool
            {
                $key = $scope->installationId.'|'.$scope->siteId.'|'.$scope->locale;

                return in_array($fileRef, $this->allowed[$key] ?? [], true);
            }
        };
    }

    public function testBatchedQueriesOn1And12And24PointsAndThreeRepeatedLists(): void
    {
        $approvedPhotos = [];
        for ($i = 1; $i <= 24; ++$i) {
            $approvedPhotos[] = sprintf('00000000-0000-7000-8000-%012d', $i * 10 + 1);
            $approvedPhotos[] = sprintf('00000000-0000-7000-8000-%012d', $i * 10 + 2);
        }
        $siteAKey = $this->siteA->installationId.'|'.$this->siteA->siteId.'|'.$this->siteA->locale;
        $rows = new PointRows(
            app(DatabaseManager::class),
            photoVerifier: $this->makePhotoVerifier([$siteAKey => $approvedPhotos]),
        );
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

    public function testPhotoUsageVerifierEnforcesFailClosedSiteAndLocaleApproval(): void
    {
        $approvedUuid = '00000000-0000-7000-8000-000000000501';
        $unapprovedUuid = '00000000-0000-7000-8000-000000000599';
        $siteAKey = $this->siteA->installationId.'|'.$this->siteA->siteId.'|'.$this->siteA->locale;
        $verifier = $this->makePhotoVerifier([$siteAKey => [$approvedUuid]]);

        $rowsNoVerifier = new PointRows(app(DatabaseManager::class), photoVerifier: null);
        $rowsVerified = new PointRows(app(DatabaseManager::class), photoVerifier: $verifier);
        $this->asStaffA(fn () => $rowsVerified->saveCity($this->siteA, 'c1', 'Новосибирск'));
        $this->asStaffB(fn () => $rowsVerified->saveCity($this->siteB, 'c-b', 'London'));

        $ticketsBefore = $this->assertCleanScopeTickets();

        // 1) Missing verifier -> fail-closed rejection (zero write tickets, zero DB rows)
        try {
            $this->asStaffA(fn () => $rowsNoVerifier->createPointV2($this->siteA, new PointChange(
                id: 'photo-no-verifier',
                cityId: 'c1',
                title: 'Без верификатора',
                address: 'Северная ул., д. 1',
                district: 'Северный',
                photos: [new PointPhotoInput($approvedUuid, 'Вход', false)],
            )));
            self::fail('Expected PickupDomainException(photo_usage_verifier_unavailable)');
        } catch (PickupDomainException $e) {
            self::assertSame('photo_usage_verifier_unavailable', $e->errorCode);
        }

        // 2) Unapproved UUID in Site A -> rejected
        try {
            $this->asStaffA(fn () => $rowsVerified->createPointV2($this->siteA, new PointChange(
                id: 'photo-unapproved',
                cityId: 'c1',
                title: 'Неподтверждённое фото',
                address: 'Северная ул., д. 2',
                district: 'Северный',
                photos: [new PointPhotoInput($unapprovedUuid, 'Вход', false)],
            )));
            self::fail('Expected PickupDomainException(unapproved_photo_usage)');
        } catch (PickupDomainException $e) {
            self::assertSame('unapproved_photo_usage', $e->errorCode);
        }

        // 3) UUID approved ONLY for (Site A, ru) attempted in (Site B, en) -> rejected!
        try {
            $this->asStaffB(fn () => $rowsVerified->createPointV2($this->siteB, new PointChange(
                id: 'photo-wrong-site',
                cityId: 'c-b',
                title: 'Foreign photo',
                address: 'Baker st, 1',
                district: 'Westminster',
                photos: [new PointPhotoInput($approvedUuid, 'Entrance', false)],
            )));
            self::fail('Expected PickupDomainException(unapproved_photo_usage) across site/locale boundary');
        } catch (PickupDomainException $e) {
            self::assertSame('unapproved_photo_usage', $e->errorCode);
        }

        self::assertSame($ticketsBefore, $this->assertCleanScopeTickets(), 'Photo rejections must fail before opening LocalWrite');
        self::assertNull($this->readPointInFreshConnection($this->siteA, 'photo-no-verifier'));
        self::assertNull($this->readPointInFreshConnection($this->siteA, 'photo-unapproved'));
        self::assertNull($this->readPointInFreshConnection($this->siteB, 'photo-wrong-site'));

        // 4) Approved UUID in (Site A, ru) -> saved and appears in PreparePointSnapshot!
        $this->asStaffA(fn () => $rowsVerified->createPointV2($this->siteA, new PointChange(
            id: 'photo-ok',
            cityId: 'c1',
            title: 'Подтверждённое фото',
            address: 'Северная ул., д. 3',
            district: 'Северный',
            photos: [new PointPhotoInput($approvedUuid, 'Вывеска', false)],
        )));
        $prepare = new PreparePointSnapshot($rowsVerified, app(DatabaseManager::class));
        $snap = $this->asStaffA(fn () => $prepare->handle($this->siteA, app(Viewer::class), new CollectionKey('c1', 12, null, 2)));
        self::assertCount(1, $snap->items);
        self::assertSame($approvedUuid, $snap->items[0]['photos'][0]['fileRef']);
    }

    public function testConfirmDetectsCityRenameEarlierInsertAndPhotoReorderWithoutCreatingWriteTickets(): void
    {
        $siteAKey = $this->siteA->installationId.'|'.$this->siteA->siteId.'|'.$this->siteA->locale;
        $verifier = $this->makePhotoVerifier([
            $siteAKey => [
                '00000000-0000-7000-8000-000000000201',
                '00000000-0000-7000-8000-000000000202',
            ],
        ]);
        $rows = new PointRows(app(DatabaseManager::class), photoVerifier: $verifier);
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

        // T07-R1-06: Guest MUST NOT be able to read unconfirmed editorial draft from PreparePointSnapshot!
        $reader = new ListPickupPoints($rows);
        try {
            $this->asGuestA(fn () => $reader->handle(
                $this->siteA,
                Viewer::guest(),
                new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $snap1),
            ));
            self::fail('Expected Denied(unconfirmed_snapshot) when guest reads editorial draft from PreparePointSnapshot');
        } catch (Denied $e) {
            self::assertSame('unconfirmed_snapshot', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        $ticketsBeforeConfirm = $this->assertCleanScopeTickets();
        $ok = $this->asStaffA(fn () => $confirm->handle($this->siteA, app(Viewer::class), new ExpectedSourceDigest($key, $snap1->sourceDigest)));
        self::assertSame(SnapshotCheck::STATUS_UNCHANGED, $ok->status);
        self::assertSame($ticketsBeforeConfirm, $this->assertCleanScopeTickets());

        // Promoting confirmed draft into ConfirmedSnapshot allows guest read with zero cst_* queries!
        $confirmed = ConfirmedSnapshot::fromConfirmedRecord($snap1, $ok, revision: 'r8', generation: 'g42', confirmedBy: 'flexcms/publish');
        $guestConfirmed = $this->asGuestA(fn () => $reader->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $confirmed),
        ));
        self::assertSame('r8', $guestConfirmed->revision);
        self::assertSame(['p010'], array_column($guestConfirmed->items, 'id'));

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

        // Negative: cannot promote snapshot when ConfirmPointSnapshot returned source_changed!
        try {
            ConfirmedSnapshot::fromConfirmedRecord($snap1, $afterEarlierInsert, revision: 'r9', generation: 'g43', confirmedBy: 'flexcms/publish');
            self::fail('Expected PickupDomainException(snapshot_not_confirmed) on source_changed');
        } catch (PickupDomainException $e) {
            self::assertSame('snapshot_not_confirmed', $e->errorCode);
        }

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

    private const string HISTORICAL_R7_SHA256 = '095337c0f948f917f21ced2c4b5084fd1db0ad3276f4d89c9c726bb23d18173f';

    public function testGuestReadOfConfirmedOldSnapshotNeverTouchesWorkingTablesAndEnforcesGeneratedClosedFields(): void
    {
        $fixturePath = $this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/snapshot-r7.json';
        self::assertSame(
            self::HISTORICAL_R7_SHA256,
            hash_file('sha256', $fixturePath),
            'Historical r7/g41 fixture must remain unmodified (bb07f84 SHA-256)',
        );
        $fixtureData = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('confirmed', $fixtureData);
        self::assertArrayNotHasKey('confirmedBy', $fixtureData);

        $historyLoader = new HistoricalSnapshotLoader(
            trustedSiteId: $this->siteA->siteId,
            trustedRevision: 'r7',
            trustedGeneration: 'g41',
            authority: 'flexcms/historical-archive',
            expectedSha256: self::HISTORICAL_R7_SHA256,
        );
        $r7 = $historyLoader->loadFile($this->siteA, $fixturePath);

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

        // T07-R1-04: hide_field(pickup.hours_text) -> generate PickupPointFields -> read r7 WITHOUT manual closedFields!
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/schema.lock.json');
        $hidePlan = (new ProposalImporter($compiler))->handle(
            new FormProposal(
                baseDigest: $v1Lock->digest,
                operation: 'hide_field',
                fieldId: 'pickup.hours_text',
            ),
            PickupPointType::describeV1(),
            $v1Lock,
        );
        $genNs = 'Studio\\Pickup\\Generated\\HideHours_'.bin2hex(random_bytes(5));
        $genCode = str_replace('namespace Studio\\Pickup\\Generated;', "namespace {$genNs};", $hidePlan->generatedFieldsPhp);
        $genFile = $this->workDir.'/GeneratedPickupPointFields.php';
        file_put_contents($genFile, $genCode);
        require_once $genFile;
        /** @var class-string $generatedFieldsClass */
        $generatedFieldsClass = $genNs.'\\PickupPointFields';

        // Pure CMS reader using the generated PickupPointFields (NO manual closedFields passed!)
        $cmsList = new ListPickupPoints($rows, null, $generatedFieldsClass);
        $workingTableQueries = 0;
        DB::listen(static function (QueryExecuted $e) use (&$workingTableQueries): void {
            if (str_contains($e->sql, 'cst_')) {
                ++$workingTableQueries;
            }
        });

        $publicList = $this->asGuestA(fn () => $cmsList->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $r7),
        ));

        self::assertSame(0, $workingTableQueries, 'Public guest read of confirmed snapshot must execute ZERO SQL queries against working cst_* tables');
        self::assertSame('r7', $publicList->revision);
        self::assertSame(1, $publicList->sourceSchemaVersion);
        self::assertNotContains('district', $publicList->projectedFields);
        self::assertNotContains('hoursText', $publicList->projectedFields, 'Generated PickupPointFields after hide_field must strip hoursText without manual closedFields');
        self::assertSame('Пункт на площади', $publicList->items[0]['title']);
        self::assertArrayNotHasKey('hoursText', $publicList->items[0]);
        self::assertArrayNotHasKey('hoursText', $publicList->items[1]);
        self::assertSame('standalone', $publicList->items[0]['mode']);
        self::assertSame('linked', $publicList->items[1]['mode']);
        self::assertSame('adapter_unavailable', $publicList->items[1]['status']);
        self::assertFalse($publicList->items[1]['canSelect']);

        // Store adapter disabled point renders 'Самовывоз временно недоступен' without button or stale address
        $disabledCalls = [];
        $disabledAdapter = new class($disabledCalls) implements LinkedPointAdapter
        {
            /** @param list<array{0: string, 1: string}> $calls */
            public function __construct(private array &$calls) {}

            public function check(SiteScope $scope, string $provider, string $code): LinkedPointAvailability
            {
                $this->calls[] = [$provider, $code];

                return new LinkedPointAvailability(
                    exists: true,
                    available: false,
                    operationalAddress: 'Устаревший адрес склада, 99',
                    reason: 'disabled',
                );
            }
        };
        $storeList = new ListPickupPoints($rows, $disabledAdapter);
        $storeRes = $this->asGuestA(fn () => $storeList->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $r7),
        ));
        self::assertSame([['local', 'p1']], $disabledCalls);
        self::assertSame('info2', $storeRes->items[1]['id']);
        self::assertSame('temporarily_unavailable', $storeRes->items[1]['status']);
        self::assertSame(ListPickupPoints::UNAVAILABLE_MESSAGE, $storeRes->items[1]['message']);
        self::assertNull($storeRes->items[1]['address']);
        self::assertFalse($storeRes->items[1]['canSelect']);

        // T07-R1-09: Render real studio.pickup-points (default AND compact) through PickupModule::manifest() + PointListViewAdapter!
        $renderAutoload = $this->repoRoot.'/packages/render/src/autoload.php';
        if (is_file($renderAutoload)) {
            require_once $renderAutoload;
        }
        $moduleManifest = (new PickupModule())->manifest();
        self::assertContains(\Studio\Pickup\Blocks\PickupPoints\Definition::class, $moduleManifest->components);

        $compileOut = $this->workDir.'/render-out';
        mkdir($compileOut.'/bootstrap/cache', 0755, true);
        mkdir($compileOut.'/storage/framework/views', 0755, true);
        mkdir($compileOut.'/public/assets', 0755, true);

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyCssDir = getenv('THEMEPLY_CSS_DIR') ?: ($this->repoRoot.'/tests/Fixtures/themeply/packages/css');

        $cleanThemeDir = $this->workDir.'/themes/base';
        mkdir($cleanThemeDir, 0755, true);
        file_put_contents($cleanThemeDir.'/theme.json', json_encode([
            'key' => 'base',
            'parent' => null,
            'defaults' => [],
            'tokens' => [
                '--site-ink' => '#172737',
                '--site-accent' => '#125644',
                '--site-paper' => '#ffffff',
            ],
        ], JSON_THROW_ON_ERROR));

        $registry = (new CompileBlocks())->handle(new ReleaseInputs(
            releaseId: 't07-r2-render',
            baseRelease: 'b1',
            profile: 'cms',
            sources: [
                new BlockPackageSource(
                    $moduleManifest,
                    $this->repoRoot.'/packages/studio-pickup',
                    'Studio\\Pickup\\Blocks\\',
                ),
            ],
            themes: [$cleanThemeDir],
            projects: [],
            allowedRoots: [$this->repoRoot.'/packages/studio-pickup', $this->workDir.'/themes'],
            cacheFile: $compileOut.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $compileOut.'/storage/framework/views',
            publicAssetsDir: $compileOut.'/public/assets',
            themeply: [
                'commit' => $workspaceJson['themeon']['commit'],
                'lock' => $themeJson['lock'],
                'export' => './reset.css',
                'sourceSha256' => $themeJson['sha256'],
                'packageJsonPath' => $themeplyCssDir.'/package.json',
                'distDir' => $themeplyCssDir.'/dist',
                'variants' => $themeJson['variants'],
            ],
        ));

        $blockView = PointListViewAdapter::toBlockView($storeRes, 'Пункты выдачи');
        $renderer = new RenderPage();
        foreach (['default', 'compact'] as $variant) {
            $presentation = new PagePresentation(
                pageId: 'pickup-'.$variant,
                theme: 'base',
                blocks: [new BlockPresentation('blk-1', 'studio.pickup-points', $variant, 'main', $blockView)],
                registry: $registry,
            );
            $preview = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Preview);
            self::assertSame("packages/studio-pickup/blocks/PickupPoints/views/{$variant}.blade.php", $preview->trace[0]['view']);
            $rendered = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Public);
            self::assertStringContainsString('Пункт на площади', $rendered->html, "Variant {$variant} must render standalone title");
            self::assertStringContainsString('Тестовая площадь, 1', $rendered->html, "Variant {$variant} must render standalone address");
            self::assertStringContainsString('Вход со двора', $rendered->html, "Variant {$variant} must render linked point title");
            self::assertStringContainsString(ListPickupPoints::UNAVAILABLE_MESSAGE, $rendered->html, "Variant {$variant} must render unavailable message for disabled linked point");
            self::assertStringNotContainsString('Устаревший адрес склада, 99', $rendered->html, "Variant {$variant} must not render stale operational address");
            self::assertStringNotContainsString('<button', strtolower($rendered->html), "Variant {$variant} must not render selection button for disabled point");
        }

        // T07-V2-R1-01: Render disabled linked point (info2, local:p1, exists=true, available=false)
        // through PointListViewAdapter on real agency + s1 override composition (default AND compact).
        $agencyOut = $this->workDir.'/render-agency-s1';
        mkdir($agencyOut.'/bootstrap/cache', 0755, true);
        mkdir($agencyOut.'/storage/framework/views', 0755, true);
        mkdir($agencyOut.'/public/assets', 0755, true);

        $agencyRegistry = (new CompileBlocks())->handle(new ReleaseInputs(
            releaseId: 't07-v2-r2-agency-s1',
            baseRelease: 'b1',
            profile: 'cms',
            sources: [
                new BlockPackageSource(
                    $moduleManifest,
                    $this->repoRoot.'/packages/studio-pickup',
                    'Studio\\Pickup\\Blocks\\',
                ),
            ],
            themes: [$this->repoRoot.'/themes/agency', $this->repoRoot.'/themes/showcase'],
            projects: ['s1' => $this->repoRoot.'/projects/s1'],
            allowedRoots: [
                $this->repoRoot.'/packages/studio-pickup',
                $this->repoRoot.'/themes',
                $this->repoRoot.'/projects',
            ],
            cacheFile: $agencyOut.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $agencyOut.'/storage/framework/views',
            publicAssetsDir: $agencyOut.'/public/assets',
            themeply: [
                'commit' => $workspaceJson['themeon']['commit'],
                'lock' => $themeJson['lock'],
                'export' => './reset.css',
                'sourceSha256' => $themeJson['sha256'],
                'packageJsonPath' => $themeplyCssDir.'/package.json',
                'distDir' => $themeplyCssDir.'/dist',
                'variants' => $themeJson['variants'],
            ],
        ));

        $expectedOverrides = [
            'default' => ['layer' => 'theme', 'view' => 'themes/agency/blocks/studio.pickup-points/default.blade.php'],
            'compact' => ['layer' => 'project', 'view' => 'projects/s1/blocks/studio.pickup-points/compact.blade.php'],
        ];
        foreach ($expectedOverrides as $variant => $expectedMeta) {
            $presentation = new PagePresentation(
                pageId: 'pickup-agency-s1-'.$variant,
                theme: 'agency',
                blocks: [new BlockPresentation('blk-1', 'studio.pickup-points', $variant, 'main', $blockView)],
                registry: $agencyRegistry,
            );
            $preview = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Preview);
            self::assertSame($expectedMeta['layer'], $preview->trace[0]['layer']);
            self::assertSame($expectedMeta['view'], $preview->trace[0]['view']);

            $rendered = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Public);
            self::assertStringContainsString('Пункт на площади', $rendered->html, "Override {$variant} must render standalone title");
            self::assertStringContainsString('Тестовая площадь, 1', $rendered->html, "Override {$variant} must render standalone address");
            self::assertStringContainsString('Вход со двора', $rendered->html, "Override {$variant} must render disabled linked point title");
            self::assertStringContainsString(
                '<span class="pickup__message">'.ListPickupPoints::UNAVAILABLE_MESSAGE.'</span>',
                $rendered->html,
                "Override {$variant} must render unavailable message for disabled linked point",
            );
            self::assertStringNotContainsString('Устаревший адрес склада, 99', $rendered->html, "Override {$variant} must not leak stale operational address");
            self::assertStringNotContainsString('<button', strtolower($rendered->html), "Override {$variant} must not render selection button");
            self::assertStringNotContainsString('<script', strtolower($rendered->html), "Override {$variant} must not emit script tags");

            // Negative escaping probe: HTML/script payload in $point->message must be Blade-escaped in both overrides.
            $xssView = clone $blockView;
            $xssItem = clone $blockView->items[1];
            $xssItem->message = '<b>&"x"</b><script>alert(1)</script>';
            $xssView->items = [$blockView->items[0], $xssItem];
            $xssRendered = $renderer->handle(
                new SiteContext('s1'),
                new PagePresentation(
                    pageId: 'pickup-agency-s1-xss-'.$variant,
                    theme: 'agency',
                    blocks: [new BlockPresentation('blk-xss', 'studio.pickup-points', $variant, 'main', $xssView)],
                    registry: $agencyRegistry,
                ),
                RenderMode::Public,
            );
            self::assertStringNotContainsString('<script>alert(1)</script>', $xssRendered->html, "Override {$variant} must escape HTML in message");
            self::assertStringContainsString(
                '&lt;b&gt;&amp;&quot;x&quot;&lt;/b&gt;&lt;script&gt;alert(1)&lt;/script&gt;',
                $xssRendered->html,
                "Override {$variant} must output Blade-escaped message",
            );
        }

        // Negative: guest without confirmed snapshot is rejected
        try {
            $this->asGuestA(fn () => $cmsList->handle($this->siteA, Viewer::guest(), new PointSelection(cityId: 'c1')));
            self::fail('Expected Denied(snapshot_required) for guest without snapshot');
        } catch (Denied $e) {
            self::assertSame('snapshot_required', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        // Negative: guest with editorial draft RecordSnapshot is rejected (even if revision != 'draft')
        $draftSnap = RecordSnapshot::fromFixtureArray($this->siteA, $fixtureData);
        try {
            $this->asGuestA(fn () => $cmsList->handle($this->siteA, Viewer::guest(), new PointSelection(cityId: 'c1', snapshot: $draftSnap)));
            self::fail('Expected Denied(unconfirmed_snapshot) for editorial RecordSnapshot');
        } catch (Denied $e) {
            self::assertSame('unconfirmed_snapshot', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        // Negative: snapshot from site B rejected in site A context
        $siteBFixture = $fixtureData;
        $siteBFixture['collection']['locale'] = $this->siteB->locale;
        $foreignSnap = ConfirmedSnapshot::fromHistoricalArchive(
            scope: $this->siteB,
            data: $siteBFixture,
            trustedSiteId: $this->siteB->siteId,
            trustedRevision: 'r7',
            trustedGeneration: 'g41',
            authority: 'flexcms/historical-archive',
        );
        try {
            $this->asGuestA(fn () => $cmsList->handle($this->siteA, Viewer::guest(), new PointSelection(cityId: 'c1', snapshot: $foreignSnap)));
            self::fail('Expected Denied(hidden) for foreign-site snapshot');
        } catch (Denied $e) {
            self::assertSame('hidden', $e->getMessage());
            self::assertSame(404, $e->getCode());
        }
    }

    public function testHistoricalArchiveBoundaryRejectionsAndDraftIsolation(): void
    {
        $fixturePath = $this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/snapshot-r7.json';
        $fixtureShaBefore = hash_file('sha256', $fixturePath);
        self::assertSame(self::HISTORICAL_R7_SHA256, $fixtureShaBefore);
        $rawFixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('confirmed', $rawFixture);
        self::assertArrayNotHasKey('confirmedBy', $rawFixture);

        $rows = new PointRows(app(DatabaseManager::class));
        $prepare = new PreparePointSnapshot($rows, app(DatabaseManager::class));
        $this->asStaffA(function () use ($rows): void {
            $rows->saveCity($this->siteA, 'c1', 'Новосибирск');
            $rows->createPointV2($this->siteA, new PointChange(
                id: 'live-draft-1',
                cityId: 'c1',
                title: 'Живой черновик',
                address: 'Северная ул., д. 50',
                district: 'Северный',
            ));
        });

        $draftFromPrepare = $this->asStaffA(fn (): RecordSnapshot => $prepare->handle(
            $this->siteA,
            app(Viewer::class),
            new CollectionKey(cityId: 'c1', limit: 12, schemaVersion: 2),
        ));
        self::assertSame('draft', $draftFromPrepare->revision);

        $ticketsBefore = $this->assertCleanScopeTickets();
        $liveRowBefore = $this->readPointInFreshConnection($this->siteA, 'live-draft-1');
        self::assertNotNull($liveRowBefore);

        // Branch 1: Unmodified historical fixture (r7/g41, SHA 095337c0...) loads via trusted HistoricalSnapshotLoader
        // and serves guest ListPickupPoints::handle with zero SQL on working cst_* tables.
        $loader = new HistoricalSnapshotLoader(
            trustedSiteId: $this->siteA->siteId,
            trustedRevision: 'r7',
            trustedGeneration: 'g41',
            authority: 'flexcms/historical-archive',
            expectedSha256: self::HISTORICAL_R7_SHA256,
        );
        $r7 = $loader->loadFile($this->siteA, $fixturePath);
        self::assertSame('r7', $r7->revision);
        self::assertSame('g41', $r7->generation);
        self::assertSame('flexcms/historical-archive', $r7->confirmedBy);

        $reader = new ListPickupPoints($rows);
        $cstQueries = 0;
        DB::listen(static function (QueryExecuted $e) use (&$cstQueries): void {
            if (str_contains($e->sql, 'cst_')) {
                ++$cstQueries;
            }
        });
        $guestList = $this->asGuestA(fn () => $reader->handle(
            $this->siteA,
            Viewer::guest(),
            new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $r7),
        ));
        self::assertSame(0, $cstQueries);
        self::assertSame(['info1', 'info2'], array_column($guestList->items, 'id'));
        self::assertSame('r7', $guestList->revision);
        self::assertSame(1, $guestList->sourceSchemaVersion);

        // Branch 2a: Direct RecordSnapshot::fromFixtureArray(...) to guest ListPickupPoints -> 403 unconfirmed_snapshot
        $rawRecord = RecordSnapshot::fromFixtureArray($this->siteA, $rawFixture);
        try {
            $this->asGuestA(fn () => $reader->handle(
                $this->siteA,
                Viewer::guest(),
                new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $rawRecord),
            ));
            self::fail('Expected Denied(unconfirmed_snapshot, 403) for RecordSnapshot::fromFixtureArray');
        } catch (Denied $e) {
            self::assertSame('unconfirmed_snapshot', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        // Branch 2b: Direct PreparePointSnapshot draft to guest ListPickupPoints -> 403 unconfirmed_snapshot
        try {
            $this->asGuestA(fn () => $reader->handle(
                $this->siteA,
                Viewer::guest(),
                new PointSelection(cityId: 'c1', readerVersion: 2, snapshot: $draftFromPrepare),
            ));
            self::fail('Expected Denied(unconfirmed_snapshot, 403) for PreparePointSnapshot draft');
        } catch (Denied $e) {
            self::assertSame('unconfirmed_snapshot', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        // Branch 2c: ConfirmedSnapshot::fromFixtureArray on raw r7 without confirmed=true -> 409 unconfirmed_snapshot
        try {
            ConfirmedSnapshot::fromFixtureArray($this->siteA, $rawFixture);
            self::fail('Expected PickupDomainException(unconfirmed_snapshot, 409) for raw fixture without confirmed=true');
        } catch (PickupDomainException $e) {
            self::assertSame('unconfirmed_snapshot', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        // Branch 2d: Foreign site in HistoricalSnapshotLoader -> 403 historical_site_mismatch
        try {
            $loader->loadFile($this->siteB, $fixturePath);
            self::fail('Expected PickupDomainException(historical_site_mismatch, 403) when scope site differs from trustedSiteId');
        } catch (PickupDomainException $e) {
            self::assertSame('historical_site_mismatch', $e->errorCode);
            self::assertSame(403, $e->getCode());
        }

        // Branch 2e: Foreign locale in payload -> 403 historical_site_mismatch
        $wrongLocale = $rawFixture;
        $wrongLocale['collection']['locale'] = 'en';
        try {
            $loader->loadArray($this->siteA, $wrongLocale);
            self::fail('Expected PickupDomainException(historical_site_mismatch, 403) on mismatched collection locale');
        } catch (PickupDomainException $e) {
            self::assertSame('historical_site_mismatch', $e->errorCode);
            self::assertSame(403, $e->getCode());
        }

        // Branch 2f: Revision mismatch -> 409 historical_revision_mismatch
        try {
            (new HistoricalSnapshotLoader($this->siteA->siteId, 'r8', 'g41', 'flexcms/historical-archive'))
                ->loadArray($this->siteA, $rawFixture);
            self::fail('Expected PickupDomainException(historical_revision_mismatch, 409)');
        } catch (PickupDomainException $e) {
            self::assertSame('historical_revision_mismatch', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        // Branch 2g: Generation mismatch -> 409 historical_generation_mismatch
        try {
            (new HistoricalSnapshotLoader($this->siteA->siteId, 'r7', 'g42', 'flexcms/historical-archive'))
                ->loadArray($this->siteA, $rawFixture);
            self::fail('Expected PickupDomainException(historical_generation_mismatch, 409)');
        } catch (PickupDomainException $e) {
            self::assertSame('historical_generation_mismatch', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        // Branch 2h: Empty trusted context (siteId, revision, generation, authority) -> 409 invalid_historical_context
        foreach ([
            ['', 'r7', 'g41', 'flexcms/historical-archive'],
            [$this->siteA->siteId, '', 'g41', 'flexcms/historical-archive'],
            [$this->siteA->siteId, 'r7', '', 'flexcms/historical-archive'],
            [$this->siteA->siteId, 'r7', 'g41', ''],
        ] as [$siteId, $rev, $gen, $auth]) {
            try {
                new HistoricalSnapshotLoader($siteId, $rev, $gen, $auth);
                self::fail('Expected PickupDomainException(invalid_historical_context, 409) in HistoricalSnapshotLoader');
            } catch (PickupDomainException $e) {
                self::assertSame('invalid_historical_context', $e->errorCode);
                self::assertSame(409, $e->getCode());
            }

            try {
                ConfirmedSnapshot::fromHistoricalArchive($this->siteA, $rawFixture, $siteId, $rev, $gen, $auth);
                self::fail('Expected PickupDomainException(invalid_historical_context, 409) in ConfirmedSnapshot::fromHistoricalArchive');
            } catch (PickupDomainException $e) {
                self::assertSame('invalid_historical_context', $e->errorCode);
                self::assertSame(409, $e->getCode());
            }
        }

        // Branch 2i: Draft revision or explicit confirmed=false -> 409 unconfirmed_snapshot
        try {
            new HistoricalSnapshotLoader($this->siteA->siteId, 'draft', 'g41', 'flexcms/historical-archive');
            self::fail('Expected PickupDomainException(unconfirmed_snapshot, 409) for draft trustedRevision');
        } catch (PickupDomainException $e) {
            self::assertSame('unconfirmed_snapshot', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        $explicitlyUnconfirmed = $rawFixture;
        $explicitlyUnconfirmed['confirmed'] = false;
        try {
            $loader->loadArray($this->siteA, $explicitlyUnconfirmed);
            self::fail('Expected PickupDomainException(unconfirmed_snapshot, 409) for confirmed=false');
        } catch (PickupDomainException $e) {
            self::assertSame('unconfirmed_snapshot', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        // Branch 2j: Tampered pinned SHA-256 digest -> 409 historical_digest_mismatch
        try {
            (new HistoricalSnapshotLoader(
                trustedSiteId: $this->siteA->siteId,
                trustedRevision: 'r7',
                trustedGeneration: 'g41',
                authority: 'flexcms/historical-archive',
                expectedSha256: str_repeat('0', 64),
            ))->loadFile($this->siteA, $fixturePath);
            self::fail('Expected PickupDomainException(historical_digest_mismatch, 409) for mismatched file digest');
        } catch (PickupDomainException $e) {
            self::assertSame('historical_digest_mismatch', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        // Branch 2k: Mismatched confirmedBy authority in payload -> 409 historical_authority_mismatch
        $wrongAuthority = $rawFixture;
        $wrongAuthority['confirmedBy'] = 'untrusted/caller';
        try {
            $loader->loadArray($this->siteA, $wrongAuthority);
            self::fail('Expected PickupDomainException(historical_authority_mismatch, 409) for mismatched confirmedBy');
        } catch (PickupDomainException $e) {
            self::assertSame('historical_authority_mismatch', $e->errorCode);
            self::assertSame(409, $e->getCode());
        }

        // Verify post-state equals pre-state (control tickets, DB row in fresh PG connection, fixture SHA-256, context)
        self::assertSame($ticketsBefore, $this->assertCleanScopeTickets(), 'Historical reads/rejections must not create write tickets');
        self::assertSame($liveRowBefore, $this->readPointInFreshConnection($this->siteA, 'live-draft-1'));
        self::assertSame($fixtureShaBefore, hash_file('sha256', $fixturePath));
        self::assertFalse(app()->bound(SiteScope::class));
        $this->assertEpochCloseDrainReopen();
    }
}
