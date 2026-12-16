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

            // Persist machine-verifiable timeline + snapshots into protocol (T11-R1-16).
            $this->recordProtocol('crossing_read_timeline', [
                'writerPid' => $writerPid,
                'readerPid' => $readerPid,
                'g1ManifestHash' => $g1Receipt->manifestHash,
                'g2ManifestHash' => $g2Receipt->manifestHash,
                'timeline' => $timeline,
                'g1SnapshotHtmlSha256' => hash('sha256', $readerAResult['html']),
                'g2SnapshotHtmlSha256' => hash('sha256', $readerCResult['html']),
            ]);
        } finally {
            DB::purge('reader_a');
        }
    }

    /**
     * T11-R1-16: Two writers prepare different commands against the same base generation g1
     * and race to commit against PostgreSQL on distinct connections/PIDs.
     * Exactly one succeeds (g2); the competing writer fails with 409 head_changed and leaves DB/tickets clean!
     */
    public function testTwoWritersCompetingOnSameBaseGeneration(): void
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
            'sess-w-base',
        ));
        $g1 = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'w-base-g1')));
        self::assertSame(1, $g1->generation);

        // Prepare two DIFFERENT changes concurrently against the exact same baseGeneration = 1!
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

        // Writer 1 commits first on primary PG connection.
        $w1Pid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $g2 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($candWriter1, 'two-writers-w1'),
        ));
        self::assertSame(2, $g2->generation);

        // Writer 2 attempts commit on a fresh PostgreSQL connection (verified distinct PID!) -> 409 head_changed!
        $beforeW2 = $this->dbSnapshot();
        DB::purge('pgsql');
        $w2Pid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($w1Pid, $w2Pid, 'Writer 2 must use a distinct PostgreSQL backend PID');

        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($candWriter2, 'two-writers-w2'),
            ));
            self::fail('Expected 409 head_changed for competing writer');
        } catch (PublicationException $e) {
            self::assertSame('head_changed', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Verify DB completely unchanged by losing writer, 2 generations total, 0 pending tickets!
        self::assertSame($beforeW2, $this->dbSnapshot());
        self::assertSame(2, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        self::assertCount(2, $this->readInFreshConnection('pub_generations')['rows']);
        self::assertCount(0, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'two-writers-w2'])['rows']);

        $this->recordProtocol('two_writers_race', [
            'writer1Pid' => $w1Pid,
            'writer2Pid' => $w2Pid,
            'winnerGeneration' => $g2->generation,
            'winnerOperationKey' => $g2->operationKey,
            'loserError' => 'head_changed',
            'loserStatus' => 409,
        ]);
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
