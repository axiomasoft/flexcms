<?php

declare(strict_types=1);

namespace Tests\Feature;

use Closure;
use CoreX\Data\Data\DataScope;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Events\PublicationChanged;
use FlexCMS\Publication\Events\WarmPublishedPage;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Studio\Pickup\Queries\ListPickupPoints;
use Tests\Feature\Publication\PublicationTestCase;

require_once __DIR__.'/Publication/PublicationTestCase.php';

/**
 * Concurrency, atomicity, and race verification suite required by T11.md & R2:
 * CrossingRead (with image placement T11-R1-05, no production pinnedGenerationOverride T11-R1-04),
 * TwoWriters competing on same baseGeneration (T11-R1-16), DetachedReference, LateCommit,
 * BrokenOutbox, ReverseAlias, ReorderedDelivery + physical scope check (T11-R1-04),
 * and machine-verifiable protocol persistence (T11-R1-16).
 */
final class PublicationRaceTest extends PublicationTestCase
{
    public function testCrossingReadAndTwoReadersTimeline(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);
        $media = $this->prepareRealGdGrant('upload-cross-f1', 'use-cross-delivery-intro-2');
        $grant = $media['grant'];

        // Seal delivery r2 WITH image for g1 (so CrossingRead verifies T11-R1-05: pinned g1 keeps its image when g2 drops the image placement!).
        $deliveryWithImg = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Выдача с фото', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Выдача с фото',
                        'text' => 'Ориентир по вывеске.',
                        'image' => ['fileRef' => $media['source']->fileId, 'alt' => 'Вывеска', 'decorative' => false],
                    ]),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city']),
                ]),
            ]),
            sharedSections: ['weekly' => ['limit' => 6]],
        );

        // Publish g1: delivery HAS image grant + weekly w1=6.
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $deliveryWithImg->revision],
                    'promo' => ['ru' => $revs['promo']],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
                grants: [$grant],
            ),
            'sess-race',
        ));
        $g1Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'race-g1'),
        ));
        self::assertSame(1, $g1Receipt->generation);

        // Seal g2 changes: delivery WITHOUT image placement (file/grant rights stay valid!) AND weekly w2=8.
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $deliveryNoImg = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Выдача без фото', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Выдача без фото',
                        'text' => 'Обновлённый текст.',
                    ]),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city']),
                ]),
            ]),
            sharedSections: ['weekly' => ['limit' => 8]],
        );

        // Configure an independent second PostgreSQL connection for Reader A (verified distinct backend PID!).
        DB::purge('reader_a');
        config(['database.connections.reader_a' => config('database.connections.pgsql')]);
        $readerConn = DB::connection('reader_a');
        $writerPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $readerPid = (int) $readerConn->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writerPid, $readerPid, 'Reader A must run on a distinct PostgreSQL backend PID');

        $timeline = [];
        $g2Receipt = null;
        $g2Cand = null;

        try {
            $readerGenRows = new GenerationRows($readerConn);

            // Step 1: Reader A captures head g1 on independent connection (distinct PID) and pauses!
            $capturedHead = $this->asGuestA(fn () => $readerGenRows->head($this->siteA));
            self::assertSame(1, $capturedHead->generation);
            $timeline[] = ['actor' => 'A', 'operation' => 'readHead', 'headAtCapture' => 'g'.$capturedHead->generation];

            // Step 2: While Reader A is paused after capturing g1, Writer B prepares & commits g2
            // (dropping the image placement on /delivery AND updating weekly w2=8) on primary PG connection!
            $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(
                    baseGeneration: 1,
                    revisions: [
                        'delivery' => ['ru' => $deliveryNoImg->revision],
                        'weekly' => ['ru' => $w2Key->revision],
                    ],
                ),
                'sess-race-b',
            ));
            $timeline[] = ['actor' => 'B', 'operation' => 'prepare', 'target' => 'w2+delivery-no-img', 'base' => 'g'.$g2Cand->baseGeneration];

            $g2Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($g2Cand, 'race-g2'),
            ));
            $timeline[] = ['actor' => 'B', 'operation' => 'commit', 'generation' => 'g'.$g2Receipt->generation];
            self::assertSame(2, $g2Receipt->generation);

            // Step 3: Reader A resumes using its test-only adapter returning the already-captured g1 head
            // (zero production override parameters!) and completes ENTIRELY from pinned g1!
            // T11-R1-05: Even though g2 dropped the image placement, Reader A MUST STILL render the g1 image AND w1=6!
            $readerA = new ReadPublishedPage(
                generations: new PinnedHeadGenerationRows($readerConn, $capturedHead),
                documentRows: new DocumentRows($readerConn),
                registry: app(BlockRegistry::class),
                cache: app(PageCache::class),
                listPickupPoints: app(ListPickupPoints::class),
            );
            $readerAResult = $this->asGuestA(fn () => $readerA->handle(
                scope: $this->siteA,
                viewer: Viewer::guest(),
                rawUri: '/delivery',
                requestHost: 'a.test',
            ));

            $expectedMediaSrc = sprintf('/media/%s/v%d', $grant->ref->id, $grant->ref->version);
            $timeline[] = [
                'actor' => 'A',
                'operation' => 'finish',
                'responseGeneration' => $readerAResult['generationLabel'],
                'imageSrc' => $readerAResult['blocks'][0]['data']['image']['src'] ?? null,
                'limit' => $readerAResult['blocks'][1]['data']['limit'],
            ];

            self::assertSame(200, $readerAResult['status']);
            self::assertSame(1, $readerAResult['generation']);
            self::assertSame('Выдача с фото', $readerAResult['blocks'][0]['data']['heading']);
            self::assertSame($expectedMediaSrc, $readerAResult['blocks'][0]['data']['image']['src'], 'T11-R1-05: Pinned g1 reader must keep g1 image after head switches to g2');
            self::assertStringContainsString($expectedMediaSrc, $readerAResult['html']);
            self::assertSame(6, $readerAResult['blocks'][1]['data']['limit']);
            self::assertCount(6, $readerAResult['blocks'][1]['data']['items']);

            // Standalone /media endpoint checks ACTIVE head (g2 no longer includes this grant) -> 404! (T11-R1-05)
            $this->get('https://a.test'.$expectedMediaSrc)->assertStatus(404);

            // Reader C starts AFTER commit -> reads g2 (delivery without image + weekly w2 = 8)!
            $readerCResult = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
            $timeline[] = [
                'actor' => 'C',
                'operation' => 'readHead',
                'responseGeneration' => $readerCResult['generationLabel'],
                'imageSrc' => $readerCResult['blocks'][0]['data']['image']['src'] ?? null,
                'limit' => $readerCResult['blocks'][1]['data']['limit'],
            ];
            self::assertSame(200, $readerCResult['status']);
            self::assertSame(2, $readerCResult['generation']);
            self::assertSame('Выдача без фото', $readerCResult['blocks'][0]['data']['heading']);
            self::assertNull($readerCResult['blocks'][0]['data']['image']);
            self::assertSame(8, $readerCResult['blocks'][1]['data']['limit']);
            self::assertCount(8, $readerCResult['blocks'][1]['data']['items']);

            // Writer B repeats race-g2 -> gets identical g2 receipt without new event!
            $repeat = $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($g2Cand, 'race-g2'),
            ));
            $timeline[] = ['actor' => 'B', 'operation' => 'repeat', 'generation' => 'g'.$repeat->generation, 'replayed' => $repeat->replayed];
            self::assertTrue($repeat->replayed);
            self::assertSame($g2Receipt->eventId, $repeat->eventId);

            // Relay delivers g2, duplicate g2, and late g1 -> only g2 warms, late g1 is skipped!
            $deployment = (string) (getenv('SITES_DEPLOYMENT') ?: 't03');
            $dataScope = new DataScope($deployment, self::ACCOUNT, null, 'primary', 1, 'first', $this->siteA->physical->restoreEpoch, 'user', self::PUBLISHER);
            $g2Env = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g1', 'g2', $g2Receipt->manifestHash))
                ->envelope($dataScope, $g2Receipt->eventId, 'race-g2', new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $g1Env = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g0', 'g1', $g1Receipt->manifestHash))
                ->envelope($dataScope, $g1Receipt->eventId, 'race-g1', new DateTimeImmutable('now', new DateTimeZone('UTC')));

            $w1 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $g2Env));
            $w2 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $g2Env));
            $wLate = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $g1Env));
            self::assertSame('warmed', $w1->status);
            self::assertSame('warmed', $w2->status);
            self::assertSame('skipped_stale_generation', $wLate->status);
            self::assertCount(6, $timeline);

            // Persist machine-verifiable timeline + full HTML snapshots + N09 index audit digests into protocol (T11-R1-16.3).
            $g1Snap = $this->saveProtocolSnapshot('crossing-g1-before', $readerAResult['html']);
            $g2Snap = $this->saveProtocolSnapshot('crossing-g2-after', $readerCResult['html']);
            $this->recordProtocol('crossing_read_timeline', [
                'writerPid' => $writerPid,
                'readerPid' => $readerPid,
                'g1ManifestHash' => $g1Receipt->manifestHash,
                'g2ManifestHash' => $g2Receipt->manifestHash,
                'timeline' => $timeline,
                'g1SnapshotHtmlSha256' => $g1Snap['sha256'],
                'g2SnapshotHtmlSha256' => $g2Snap['sha256'],
                'snapshots' => [
                    'before' => $g1Snap,
                    'after' => $g2Snap,
                ],
                'transitions' => [
                    $this->extractImpactAudit($g1Cand, $g1Receipt),
                    $this->extractImpactAudit($g2Cand, $g2Receipt),
                ],
            ]);
        } finally {
            DB::purge('reader_a');
        }
    }

    /**
     * T11-R1-16.2: Real overlapping 2-writer race in PostgreSQL across TWO independent OS processes & PG connections!
     * - Writer 1 (parent process) holds its open PostgreSQL transaction inside $afterOutboxHook BEFORE COMMIT
     *   (holding the FOR UPDATE lock on pub_heads and uncommitted g2).
     * - While Writer 1 is paused before COMMIT, Writer 2 is spawned in an INDEPENDENT PHP child process with its own
     *   Laravel boot and independent PostgreSQL backend PID (w2PgPid != w1PgPid) and invokes real Publish::handle().
     * - A 3rd independent observer PG connection verifies directly in pg_stat_activity / pg_blocking_pids() that:
     *   (a) pub_heads is STILL g1 (uncommitted), AND
     *   (b) Writer 2's active transaction is genuinely blocked on PostgreSQL lock held by Writer 1 (w1PgPid in pg_blocking_pids(w2PgPid))!
     * - Only AFTER live lock overlap is confirmed by PostgreSQL does Writer 1 release and COMMIT g2.
     * - Writer 2 wakes up immediately after commit, reads g2 != base g1, fails with 409 head_changed, rolls back cleanly,
     *   leaving 1 head switch (g2), 1 outbox event (two-writers-w1), 0 events for loser, and 0 unclosed corex_scope_tickets!
     */
    public function testTwoWritersCompetingOnSameBaseGeneration(): void
    {
        // Configure a shared file-backed cache store so the independent child PHP process reads candWriter2 from CandidateStore.
        $sharedCacheDir = $this->workDir.'/race-shared-cache';
        mkdir($sharedCacheDir, 0777, true);
        $this->app['config']->set('cache.stores.pub_race_file', [
            'driver' => 'file',
            'path' => $sharedCacheDir,
        ]);
        $this->app['config']->set('publication.candidate_cache_store', 'pub_race_file');
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        $this->app->forgetInstance(CandidateStore::class);

        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
            ),
            'sess-w-base',
        ));
        $g1 = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'w-base-g1')));
        self::assertSame(1, $g1->generation);

        // Prepare two DIFFERENT candidates concurrently against the exact same baseGeneration = 1!
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $delAltKey = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Выдача Writer 2', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Writer 2', 'text' => 'Текст 2']),
                    new Placement('front-7', 'studio.pickup-points', 1, 'default', 'weekly', ['collection' => 'city', 'limit' => 4]),
                ]),
            ]),
            sharedSections: ['weekly' => ['limit' => 6]],
        );

        $candWriter1 = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-writer-1',
        ));
        $candWriter2 = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['delivery' => ['ru' => $delAltKey->revision]]),
            'sess-writer-2',
        ));

        // Serialize pinned BlockRegistry('b1') & write standalone child-process worker script inside disposable workDir.
        $registrySerFile = $this->workDir.'/writer2-registry.ser';
        file_put_contents($registrySerFile, serialize($this->registry));

        $readyFile = $this->workDir.'/writer2-ready.json';
        $resultFile = $this->workDir.'/writer2-result.json';
        $configFile = $this->workDir.'/writer2-config.json';
        $workerScript = $this->workDir.'/writer2-worker.php';

        $w2Input = PublishInput::fromCandidate($candWriter2, 'two-writers-w2');
        file_put_contents($configFile, json_encode([
            'appBasePath' => getcwd(),
            'repoRoot' => $this->repoRoot,
            'sharedCacheDir' => $sharedCacheDir,
            'registrySerFile' => $registrySerFile,
            'topologyPath' => $this->topology,
            'restoreEpoch' => $this->siteA->physical->restoreEpoch,
            'publisherAuthId' => $this->publisherA->getAuthIdentifier(),
            'readyFile' => $readyFile,
            'resultFile' => $resultFile,
            'input' => [
                'operationKey' => $w2Input->operationKey,
                'baseGeneration' => $w2Input->baseGeneration,
                'revisions' => $w2Input->revisions,
                'impactRef' => $w2Input->impactRef,
                'manifestRef' => $w2Input->manifestRef,
                'sessionId' => $w2Input->sessionId,
                'purpose' => $w2Input->purpose,
            ],
        ], JSON_THROW_ON_ERROR));

        file_put_contents($workerScript, <<<'PHP'
<?php
declare(strict_types=1);

$cfg = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
chdir($cfg['appBasePath']);
putenv('SITES_TOPOLOGY='.$cfg['topologyPath']);

require_once $cfg['appBasePath'].'/vendor/autoload.php';
require_once $cfg['repoRoot'].'/packages/content/src/autoload.php';
require_once $cfg['repoRoot'].'/packages/media-publication/src/autoload.php';
require_once $cfg['repoRoot'].'/packages/studio-pickup/src/autoload.php';
require_once $cfg['repoRoot'].'/packages/render/autoload.php';
require_once $cfg['repoRoot'].'/packages/publication/src/autoload.php';
require_once $cfg['repoRoot'].'/app/Publication/autoload.php';
require_once $cfg['repoRoot'].'/tests/Feature/Publication/PublicationTestCase.php';

$app = require $cfg['appBasePath'].'/bootstrap/app.php';
$app->booting(static function () use ($app): void {
    $app->register(\FlexCMS\MediaPublication\MediaPublicationServiceProvider::class);
    $app->register(\FlexCMS\Content\ContentServiceProvider::class);
    $app->register(\Studio\Pickup\PickupServiceProvider::class);
    $app->register(\FlexCMS\Publication\PublicationServiceProvider::class);
    $app->register(\App\Providers\PublicationBindings::class);
});
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$app['config']->set('cache.stores.pub_race_file', [
    'driver' => 'file',
    'path' => $cfg['sharedCacheDir'],
]);
$app['config']->set('publication.candidate_cache_store', 'pub_race_file');
$app->forgetInstance('cache');
$app->forgetInstance('cache.store');
$app->forgetInstance(\FlexCMS\Publication\Internal\CandidateStore::class);

$journal = new \Tests\Feature\Publication\PublicationTestJournal($cfg['restoreEpoch']);
$app->instance(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class, $journal);

$registry = unserialize((string) file_get_contents($cfg['registrySerFile']), ['allowed_classes' => true]);
$app->instance(\FlexCMS\Render\Data\BlockRegistry::class, $registry);
$app->make(\FlexCMS\Publication\Internal\ReleaseStore::class)->register($registry);

$request = \Illuminate\Http\Request::create('https://a.test/');
$app->instance('request', $request);
$siteA = $app->make(\FlexCMS\Sites\ResolveSite::class)->handle(\FlexCMS\Sites\SiteInput::http($request));
$provider = $app->make(\FlexCMS\Sites\Auth\SiteUserProvider::class);
$publisher = $provider->retrieveById($cfg['publisherAuthId']);
if (!$publisher instanceof \FlexCMS\Sites\Auth\SiteUser) {
    throw new \RuntimeException('Failed to resolve publisher in Writer 2 child process');
}
auth()->guard()->setUser($publisher);

$pgPid = (int) \Illuminate\Support\Facades\DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
$osPid = getmypid();
$startedAt = microtime(true);

file_put_contents($cfg['readyFile'].'.tmp', json_encode([
    'osPid' => $osPid,
    'pgPid' => $pgPid,
    'startedAt' => $startedAt,
], JSON_THROW_ON_ERROR));
rename($cfg['readyFile'].'.tmp', $cfg['readyFile']);

$in = $cfg['input'];
$publishInput = new \FlexCMS\Publication\Data\PublishInput(
    operationKey: (string) $in['operationKey'],
    baseGeneration: $in['baseGeneration'] !== null ? (int) $in['baseGeneration'] : null,
    revisions: $in['revisions'],
    impactRef: (string) $in['impactRef'],
    manifestRef: (string) $in['manifestRef'],
    sessionId: (string) $in['sessionId'],
    purpose: (string) $in['purpose'],
);

$result = [
    'osPid' => $osPid,
    'pgPid' => $pgPid,
    'startedAt' => $startedAt,
    'caught' => false,
    'exceptionClass' => null,
    'errorCode' => null,
    'httpStatus' => null,
    'message' => null,
    'generation' => null,
    'finishedAt' => null,
];

try {
    $receipt = $app->make(\FlexCMS\Sites\Context\SiteExecution::class)->run(
        $siteA,
        \FlexCMS\Sites\Viewer::authenticated($siteA),
        static fn () => $app->make(\FlexCMS\Publication\Publish::class)->handle(
            $siteA,
            \FlexCMS\Sites\Viewer::authenticated($siteA),
            $publishInput,
        ),
    );
    $result['generation'] = $receipt->generation;
} catch (\FlexCMS\Publication\Exceptions\PublicationException $e) {
    $result['caught'] = true;
    $result['exceptionClass'] = $e::class;
    $result['errorCode'] = $e->errorCode;
    $result['httpStatus'] = $e->httpStatus;
    $result['message'] = $e->getMessage();
} catch (\Throwable $e) {
    $result['caught'] = true;
    $result['exceptionClass'] = $e::class;
    $result['message'] = $e->getMessage();
}
$result['finishedAt'] = microtime(true);

file_put_contents($cfg['resultFile'].'.tmp', json_encode($result, JSON_THROW_ON_ERROR));
rename($cfg['resultFile'].'.tmp', $cfg['resultFile']);
PHP);

        $w1OsPid = getmypid();
        $w1PgPid = 0;
        $w1Xid = '';
        $w2Proc = null;
        $w2Pipes = [];
        $overlap = [
            'observed' => false,
            'observerPid' => null,
            'observerHeadBeforeCommit' => null,
            'w2OsPid' => null,
            'w2PgPid' => null,
            'w2WaitEventType' => null,
            'w2WaitEvent' => null,
            'w2State' => null,
            'w2BlockingPids' => [],
            'w1EnteredHookAt' => null,
            'overlapObservedAt' => null,
            'w1ReleasedCommitAt' => null,
        ];

        try {
            // Writer 1 executes real Publish::handle() and pauses inside the PG transaction right before COMMIT!
            $g2 = $this->asPublisherA(function () use (
                $candWriter1,
                &$w1PgPid,
                &$w1Xid,
                &$w2Proc,
                &$w2Pipes,
                &$overlap,
                $workerScript,
                $configFile,
                $readyFile,
            ) {
                return app(Publish::class)->handle(
                    $this->siteA,
                    Viewer::authenticated($this->siteA),
                    PublishInput::fromCandidate($candWriter1, 'two-writers-w1'),
                    afterOutboxHook: function (int $nextGen) use (
                        &$w1PgPid,
                        &$w1Xid,
                        &$w2Proc,
                        &$w2Pipes,
                        &$overlap,
                        $workerScript,
                        $configFile,
                        $readyFile,
                    ): void {
                        self::assertSame(2, $nextGen);
                        $overlap['w1EnteredHookAt'] = microtime(true);
                        $w1PgPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
                        $w1Xid = (string) DB::connection('pgsql')->selectOne('SELECT pg_current_xact_id()::text AS xid')->xid;

                        // Spawn Writer 2 in a genuinely INDEPENDENT OS process & PostgreSQL connection while Writer 1 holds the PG lock!
                        $spec = [
                            0 => ['pipe', 'r'],
                            1 => ['pipe', 'w'],
                            2 => ['pipe', 'w'],
                        ];
                        $w2Proc = proc_open([PHP_BINARY, $workerScript, $configFile], $spec, $w2Pipes, getcwd());
                        self::assertIsResource($w2Proc, 'Failed to launch independent Writer 2 child process');
                        fclose($w2Pipes[0]);
                        stream_set_blocking($w2Pipes[1], false);
                        stream_set_blocking($w2Pipes[2], false);

                        // 1. Wait for Writer 2 child process to boot and connect to PostgreSQL (write readyFile).
                        $deadline = microtime(true) + 20.0;
                        while (!is_file($readyFile) && microtime(true) < $deadline) {
                            $st = proc_get_status($w2Proc);
                            if (!$st['running']) {
                                $stderr = stream_get_contents($w2Pipes[2]);
                                $stdout = stream_get_contents($w2Pipes[1]);
                                self::fail("Writer 2 exited before ready (exit={$st['exitcode']}): stderr={$stderr} stdout={$stdout}");
                            }
                            usleep(25_000);
                        }
                        self::assertFileExists($readyFile, 'Writer 2 did not signal readiness in time');
                        $ready = json_decode((string) file_get_contents($readyFile), true, flags: JSON_THROW_ON_ERROR);
                        $w2OsPid = (int) $ready['osPid'];
                        $w2PgPid = (int) $ready['pgPid'];
                        $overlap['w2OsPid'] = $w2OsPid;
                        $overlap['w2PgPid'] = $w2PgPid;

                        // 2. Open a 3rd independent observer PG connection and verify REAL lock overlap in PostgreSQL BEFORE COMMIT!
                        DB::purge('t11_race_obs');
                        config(['database.connections.t11_race_obs' => config('database.connections.pgsql')]);
                        $obs = DB::connection('t11_race_obs');
                        try {
                            $obsPid = (int) $obs->selectOne('SELECT pg_backend_pid() AS pid')->pid;
                            $overlap['observerPid'] = $obsPid;
                            $obsHead = (int) $obs->table('pub_heads')
                                ->where('installation_id', self::INSTALL)
                                ->where('site_id', self::SITE_A)
                                ->value('generation');
                            $overlap['observerHeadBeforeCommit'] = $obsHead;

                            $lockDeadline = microtime(true) + 15.0;
                            while (microtime(true) < $lockDeadline) {
                                $act = $obs->selectOne(
                                    'SELECT pid, state, wait_event_type, wait_event, pg_blocking_pids(pid) AS blocking_pids
                                     FROM pg_stat_activity
                                     WHERE pid = ?',
                                    [$w2PgPid],
                                );
                                if ($act !== null) {
                                    $rawBlocking = trim((string) ($act->blocking_pids ?? '{}'), '{}');
                                    $blockingPids = $rawBlocking === ''
                                        ? []
                                        : array_map('intval', explode(',', $rawBlocking));
                                    if (
                                        (string) $act->state === 'active'
                                        && (string) $act->wait_event_type === 'Lock'
                                        && in_array($w1PgPid, $blockingPids, true)
                                    ) {
                                        $overlap['observed'] = true;
                                        $overlap['w2State'] = (string) $act->state;
                                        $overlap['w2WaitEventType'] = (string) $act->wait_event_type;
                                        $overlap['w2WaitEvent'] = (string) $act->wait_event;
                                        $overlap['w2BlockingPids'] = $blockingPids;
                                        $overlap['overlapObservedAt'] = microtime(true);
                                        break;
                                    }
                                }
                                $st = proc_get_status($w2Proc);
                                if (!$st['running']) {
                                    break;
                                }
                                usleep(25_000);
                            }
                        } finally {
                            DB::purge('t11_race_obs');
                        }

                        $overlap['w1ReleasedCommitAt'] = microtime(true);
                        // Now return from hook -> Writer 1 COMMITS g2 and releases PG lock on pub_heads!
                    },
                );
            });
            $w1CommittedAt = microtime(true);

            self::assertSame(2, $g2->generation);

            // Wait for Writer 2 child process to finish after Writer 1 committed.
            self::assertIsResource($w2Proc);
            stream_set_blocking($w2Pipes[1], true);
            stream_set_blocking($w2Pipes[2], true);
            $w2Stdout = (string) stream_get_contents($w2Pipes[1]);
            $w2Stderr = (string) stream_get_contents($w2Pipes[2]);
            fclose($w2Pipes[1]);
            fclose($w2Pipes[2]);
            $w2Exit = proc_close($w2Proc);
            $w2Proc = null;

            self::assertSame(0, $w2Exit, "Writer 2 child process exited with {$w2Exit}: stderr={$w2Stderr} stdout={$w2Stdout}");
            self::assertFileExists($resultFile, 'Writer 2 did not write result file');
            $w2Result = json_decode((string) file_get_contents($resultFile), true, flags: JSON_THROW_ON_ERROR);

            // Assert genuine multi-process, multi-PID, PostgreSQL-lock-verified transaction overlap!
            self::assertNotSame($w1OsPid, (int) $overlap['w2OsPid'], 'Writer 1 and Writer 2 must run in distinct OS processes');
            self::assertNotSame($w1PgPid, (int) $overlap['w2PgPid'], 'Writer 1 and Writer 2 must use distinct PostgreSQL backend PIDs');
            self::assertNotSame($w1PgPid, (int) $overlap['observerPid']);
            self::assertNotSame((int) $overlap['w2PgPid'], (int) $overlap['observerPid']);
            self::assertTrue($overlap['observed'], 'PostgreSQL must observe Writer 2 actively blocked on Writer 1 lock before commit');
            self::assertSame(1, $overlap['observerHeadBeforeCommit'], 'Uncommitted g2 must NOT be visible before Writer 1 commits');
            self::assertSame('Lock', $overlap['w2WaitEventType']);
            self::assertContains($w1PgPid, $overlap['w2BlockingPids']);
            self::assertGreaterThanOrEqual((float) $overlap['w1ReleasedCommitAt'], (float) $w2Result['finishedAt'], 'Writer 2 must finish ONLY AFTER Writer 1 releases lock and commits');

            // Assert Writer 2 lost cleanly with 409 head_changed!
            self::assertTrue($w2Result['caught'], 'Writer 2 must fail with 409 head_changed');
            self::assertSame('head_changed', $w2Result['errorCode'], (string) ($w2Result['message'] ?? ''));
            self::assertSame(409, $w2Result['httpStatus']);

            // Verify DB state in fresh observer connection: single head switch g2, 2 generations, 1 winner outbox event, 0 loser events, 0 unclosed corex_scope_tickets!
            self::assertSame(2, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
            self::assertCount(2, $this->readInFreshConnection('pub_generations')['rows']);
            self::assertCount(1, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'two-writers-w1'])['rows']);
            self::assertCount(0, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'two-writers-w2'])['rows']);
            $ticketStates = $this->assertCleanScopeTickets();

            $this->recordProtocol('two_writers_race', [
                'overlappingTransactionsVerified' => true,
                'writer1OsPid' => $w1OsPid,
                'writer2OsPid' => $overlap['w2OsPid'],
                'writer1Pid' => $w1PgPid,
                'writer2Pid' => $overlap['w2PgPid'],
                'observerPid' => $overlap['observerPid'],
                'writer1Xid' => $w1Xid,
                'observerHeadBeforeCommit' => $overlap['observerHeadBeforeCommit'],
                'writer2WaitEventType' => $overlap['w2WaitEventType'],
                'writer2WaitEvent' => $overlap['w2WaitEvent'],
                'writer2BlockedByPids' => $overlap['w2BlockingPids'],
                'w1EnteredHookAt' => $overlap['w1EnteredHookAt'],
                'overlapObservedAt' => $overlap['overlapObservedAt'],
                'w1ReleasedCommitAt' => $overlap['w1ReleasedCommitAt'],
                'w1CommittedAt' => $w1CommittedAt,
                'w2FinishedAt' => $w2Result['finishedAt'],
                'winnerGeneration' => $g2->generation,
                'winnerOperationKey' => $g2->operationKey,
                'loserError' => $w2Result['errorCode'],
                'loserStatus' => $w2Result['httpStatus'],
                'winnerOutboxEvents' => 1,
                'loserOutboxEvents' => 0,
                'pendingScopeTickets' => 0,
                'localWriteTicketStates' => $ticketStates,
                'winnerIndexAudit' => $this->extractImpactAudit($candWriter1, $g2),
                'transitions' => [
                    $this->extractImpactAudit($g1Cand, $g1),
                    $this->extractImpactAudit($candWriter1, $g2),
                ],
            ]);
        } finally {
            if (is_resource($w2Proc)) {
                proc_terminate($w2Proc);
                proc_close($w2Proc);
            }
        }
    }

    public function testDetachedReferenceBetweenPrepareAndPublishAbortsBeforeHeadSwitch(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(6);

        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
            ),
            'sess-det',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'det-g1')));

        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-det',
        ));

        // Corrupt cms_references AFTER PreparePublication and BEFORE Publish!
        $deleted = DB::table('cms_references')
            ->where('installation_id', $this->siteA->installationId)
            ->where('site_id', $this->siteA->siteId)
            ->where('node_id', 'promo')
            ->where('kind', 'section')
            ->where('target', 'weekly')
            ->delete();
        self::assertSame(1, $deleted);

        $before = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($g2Cand, 'det-g2'),
            ));
            self::fail('Expected reference_index_mismatch inside Publish transaction');
        } catch (PublicationException $e) {
            self::assertSame('reference_index_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
        // Head stays g1, 0 new generations, 0 new outbox events!
        self::assertSame(1, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testLateCommitReplayAfterResponseLostAndHeadMovedToNextGeneration(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(6);

        // Publish g1.
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
            ),
            'sess-late-1',
        ));
        $g1Input = PublishInput::fromCandidate($g1Cand, 'late-key-g1');
        $g1Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $g1Input));
        self::assertSame(1, $g1Receipt->generation);

        // Another publication advances head to g2 BEFORE client retries late-key-g1!
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-late-2',
        ));
        $g2Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g2Cand, 'late-key-g2')));
        self::assertSame(2, $g2Receipt->generation);

        // Lose temporary candidate store (session lost) and retry late-key-g1 AFTER head is already g2!
        app(CandidateStore::class)->clearAll();
        $replay = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $g1Input));
        self::assertTrue($replay->replayed);
        self::assertSame(1, $replay->generation);
        self::assertSame($g1Receipt->eventId, $replay->eventId);
        self::assertSame($g1Receipt->revisions, $replay->revisions);
        // Head remains g2, total generations = 2, outbox events for late-key-g1 = 1!
        self::assertSame(2, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        self::assertCount(2, $this->readInFreshConnection('pub_generations')['rows']);
        self::assertCount(1, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'late-key-g1'])['rows']);
    }

    public function testBrokenOutboxRollsBackHeadSwitchBeforeCommit(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(6);

        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
            ),
            'sess-brk',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'brk-g1')));

        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-brk',
        ));

        $before = $this->dbSnapshot();
        $observedInsideTx = null;
        try {
            $this->asPublisherA(function () use ($g2Cand, &$observedInsideTx): void {
                app(Publish::class)->handle(
                    $this->siteA,
                    Viewer::authenticated($this->siteA),
                    PublishInput::fromCandidate($g2Cand, 'brk-g2'),
                    afterHeadSwitchHook: function (int $nextGen) use (&$observedInsideTx): void {
                        $obs = $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A]);
                        $observedInsideTx = (int) $obs['rows'][0]['generation'];
                        throw new RuntimeException('simulated_outbox_failure_before_commit');
                    },
                );
            });
            self::fail('Expected RuntimeException from simulated outbox failure');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_outbox_failure_before_commit', $e->getMessage());
        }

        self::assertSame(1, $observedInsideTx);
        self::assertSame(1, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        self::assertCount(1, $this->readInFreshConnection('pub_generations')['rows']);
        self::assertCount(0, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'brk-g2'])['rows']);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testReverseAliasRestoresCatalogWithoutCycles(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(4);

        // g1: /catalog canonical
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: ['delivery' => ['ru' => $revs['delivery']], 'weekly' => ['ru' => $revs['weekly']]],
                snapshots: ['city' => $snap->toArray()],
                routeContributions: [new RouteContribution('ru', '/catalog', 'store.catalog', 'cat-root', 'canonical', true)],
                canonicalDomain: 'shop.example.test',
            ),
            'sess-rev',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'rev-g1')));

        // g2: move /catalog -> /shop
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: [],
                routeContributions: [new RouteContribution('ru', '/shop', 'store.catalog', 'cat-root', 'canonical', true)],
                canonicalDomain: 'shop.example.test',
            ),
            'sess-rev',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g2Cand, 'rev-g2')));

        // g3: ReverseAlias -> restore /catalog after /shop!
        $g3Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 2,
                revisions: [],
                routeContributions: [new RouteContribution('ru', '/catalog', 'store.catalog', 'cat-root', 'canonical', true)],
                canonicalDomain: 'shop.example.test',
            ),
            'sess-rev',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g3Cand, 'rev-g3')));

        $cat = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/catalog', 'shop.example.test'));
        $shop = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/shop', 'shop.example.test'));
        self::assertSame(200, $cat['status']);
        self::assertSame([301, 'https://shop.example.test/catalog'], [$shop['status'], $shop['location']]);
    }

    public function testReorderedDeliveryAndStaleEpochCannotRegressVisibleResult(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
            ),
            'sess-reord',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'reord-g1')));

        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-reord',
        ));
        $g2 = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g2Cand, 'reord-g2')));

        $w3Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 10]));
        $g3Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 2, revisions: ['weekly' => ['ru' => $w3Key->revision]]),
            'sess-reord',
        ));
        $g3 = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g3Cand, 'reord-g3')));

        $epoch = $this->siteA->physical->restoreEpoch;
        $staleEpoch = str_repeat('a', 64);
        $deployment = (string) (getenv('SITES_DEPLOYMENT') ?: 't03');
        $currentScope = new DataScope($deployment, self::ACCOUNT, null, 'primary', 1, 'first', $epoch, 'user', self::PUBLISHER);
        $staleScope = new DataScope($deployment, self::ACCOUNT, null, 'primary', 1, 'first', $staleEpoch, 'user', self::PUBLISHER);
        $wrongBindingScope = new DataScope($deployment, self::ACCOUNT, null, 'secondary-wrong', 1, 'first', $epoch, 'user', self::PUBLISHER);

        $envG3 = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g2', 'g3', $g3->manifestHash))
            ->envelope($currentScope, $g3->eventId, 'reord-g3', new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $envG2 = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g1', 'g2', $g2->manifestHash))
            ->envelope($currentScope, $g2->eventId, 'reord-g2', new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $envOldEpoch = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g2', 'g3', $g3->manifestHash))
            ->envelope($staleScope, '019bf6ad-1656-7a8a-838b-5caf55918c99', 'reord-old-epoch', new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $envWrongBinding = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g2', 'g3', $g3->manifestHash))
            ->envelope($wrongBindingScope, '019bf6ad-1656-7a8a-838b-5caf55918c98', 'reord-wrong-binding', new DateTimeImmutable('now', new DateTimeZone('UTC')));

        app(PageCache::class)->clear();

        // T11-R1-04: Guest viewer is rejected by WarmPublishedPage; mismatched physical binding is skipped!
        try {
            $this->asGuestA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::guest(), $envG3));
            self::fail('Expected 403 for guest invoking WarmPublishedPage');
        } catch (PublicationException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }

        $rWrongBinding = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envWrongBinding));
        self::assertSame('skipped_physical_scope_mismatch', $rWrongBinding->status);
        self::assertSame(0, $rWrongBinding->warmedPages);

        // Deliver in reordered sequence: g3, g2, g2, oldEpoch(g3)!
        $r1 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envG3));
        $r2 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envG2));
        $r3 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envG2));
        $r4 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envOldEpoch));

        self::assertSame('warmed', $r1->status);
        self::assertSame(2, $r1->warmedPages);
        self::assertSame('skipped_stale_generation', $r2->status);
        self::assertSame(0, $r2->warmedPages);
        self::assertSame('skipped_stale_generation', $r3->status);
        self::assertSame('skipped_stale_epoch', $r4->status);
        self::assertSame(0, $r4->warmedPages);

        // Head NEVER moved by worker and visible page is still g3 (limit=10)!
        self::assertSame(3, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        $promo = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', 'a.test'));
        self::assertSame(3, $promo['generation']);
        self::assertSame(10, $promo['blocks'][0]['data']['limit']);
        self::assertTrue($promo['cacheHit']);
    }
}

/**
 * Test-only GenerationRows adapter for CrossingRead race simulation (T11-R1-04 / T11-R1-05):
 * supplies the reader's already-captured GenerationRef so production ReadPublishedPage::handle()
 * stays 100% free of test-only override parameters.
 */
final class PinnedHeadGenerationRows extends GenerationRows
{
    public function __construct(
        ConnectionInterface $connection,
        private readonly GenerationRef $capturedHead,
    ) {
        parent::__construct($connection);
    }

    public function head(SiteScope $scope): GenerationRef
    {
        return $this->capturedHead;
    }
}
