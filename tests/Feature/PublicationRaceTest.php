<?php

declare(strict_types=1);

namespace Tests\Feature;

use CoreX\Data\Data\DataScope;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\ChangeSet;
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
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Studio\Pickup\Queries\ListPickupPoints;
use Tests\Feature\Publication\PublicationTestCase;

require_once __DIR__.'/Publication/PublicationTestCase.php';

/**
 * Concurrency, atomicity, and race verification suite required by T11.md:
 * CrossingRead, DetachedReference, LateCommit, BrokenOutbox, ReverseAlias, ReorderedDelivery
 * + two-readers.json timeline across two independent PostgreSQL connections (distinct PIDs).
 */
final class PublicationRaceTest extends PublicationTestCase
{
    public function testCrossingReadAndTwoReadersTimeline(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        // Publish g1 (equivalent of g41: promo uses weekly w1=6).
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
            'sess-race',
        ));
        $g1Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'race-g1'),
        ));
        self::assertSame(1, $g1Receipt->generation);

        // Seal weekly w2=8 ahead of CrossingRead.
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));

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
            $readerA = new ReadPublishedPage(
                generations: $readerGenRows,
                documentRows: new DocumentRows($readerConn),
                registry: app(BlockRegistry::class),
                cache: app(PageCache::class),
                listPickupPoints: app(ListPickupPoints::class),
            );

            // Step 1: Reader A captures head g1 on independent connection (distinct PID) and pauses!
            $capturedHead = $this->asGuestA(fn () => $readerGenRows->head($this->siteA));
            self::assertSame(1, $capturedHead->generation);
            $timeline[] = ['actor' => 'A', 'operation' => 'readHead', 'headAtCapture' => 'g'.$capturedHead->generation];

            // Step 2: While Reader A is paused after capturing g1, Writer B prepares & commits g2 (weekly w2=8) on primary connection!
            $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
                'sess-race-b',
            ));
            $timeline[] = ['actor' => 'B', 'operation' => 'prepare', 'target' => 'w2', 'base' => 'g'.$g2Cand->baseGeneration];

            $g2Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($g2Cand, 'race-g2'),
            ));
            $timeline[] = ['actor' => 'B', 'operation' => 'commit', 'generation' => 'g'.$g2Receipt->generation];
            self::assertSame(2, $g2Receipt->generation);

            // Step 3: Reader A resumes and completes ENTIRELY from its pinned g1 snapshot (weekly w1=6, ZERO mixing of w2=8!).
            $readerAResult = $this->asGuestA(fn () => $readerA->handle(
                scope: $this->siteA,
                viewer: Viewer::guest(),
                rawUri: '/promo',
                siteAlias: 's1',
                pinnedGenerationOverride: $capturedHead->generation,
            ));

            // Reader A finishes ENTIRELY from g1 (weekly w1 = 6, ZERO mixing of w2=8!).
            $timeline[] = [
                'actor' => 'A',
                'operation' => 'finish',
                'responseGeneration' => $readerAResult['generationLabel'],
                'limit' => $readerAResult['blocks'][0]['data']['limit'],
            ];
            self::assertSame(200, $readerAResult['status']);
            self::assertSame(1, $readerAResult['generation']);
            self::assertSame(6, $readerAResult['blocks'][0]['data']['limit']);
            self::assertCount(6, $readerAResult['blocks'][0]['data']['items']);

            // Reader C starts AFTER commit -> reads g2 (weekly w2 = 8)!
            $readerCResult = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
            $timeline[] = [
                'actor' => 'C',
                'operation' => 'readHead',
                'responseGeneration' => $readerCResult['generationLabel'],
                'limit' => $readerCResult['blocks'][0]['data']['limit'],
            ];
            self::assertSame(200, $readerCResult['status']);
            self::assertSame(2, $readerCResult['generation']);
            self::assertSame(8, $readerCResult['blocks'][0]['data']['limit']);
            self::assertCount(8, $readerCResult['blocks'][0]['data']['items']);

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
        } finally {
            DB::purge('reader_a');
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
                        // While inside the uncommitted transaction, an independent PG connection MUST STILL see g1!
                        $obs = $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A]);
                        $observedInsideTx = (int) $obs['rows'][0]['generation'];
                        // Now simulate outbox failure BEFORE commit!
                        throw new RuntimeException('simulated_outbox_failure_before_commit');
                    },
                );
            });
            self::fail('Expected RuntimeException from simulated outbox failure');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_outbox_failure_before_commit', $e->getMessage());
        }

        // Independent observer saw g1 during the open TX AND still sees g1 after rollback!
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

        $cat = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/catalog', 'shop.example.test', canonicalDomainOverride: 'shop.example.test'));
        $shop = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/shop', 'shop.example.test', canonicalDomainOverride: 'shop.example.test'));
        self::assertSame(200, $cat['status']);
        self::assertSame([301, 'https://shop.example.test/catalog'], [$shop['status'], $shop['location']]);
    }

    public function testReorderedDeliveryAndStaleEpochCannotRegressVisibleResult(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        // Publish g1 -> g2 -> g3 with relay stopped.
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
        $g1 = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'reord-g1')));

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

        $envG3 = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g2', 'g3', $g3->manifestHash))
            ->envelope($currentScope, $g3->eventId, 'reord-g3', new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $envG2 = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g1', 'g2', $g2->manifestHash))
            ->envelope($currentScope, $g2->eventId, 'reord-g2', new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $envOldEpoch = (new PublicationChanged($this->siteA->installationId, $this->siteA->siteId, 'g2', 'g3', $g3->manifestHash))
            ->envelope($staleScope, '019bf6ad-1656-7a8a-838b-5caf55918c99', 'reord-old-epoch', new DateTimeImmutable('now', new DateTimeZone('UTC')));

        app(PageCache::class)->clear();

        // Deliver in reordered sequence: g3, g2, g2, oldEpoch(g3)!
        $r1 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envG3));
        $r2 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envG2));
        $r3 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envG2));
        $r4 = $this->asPublisherA(fn () => app(WarmPublishedPage::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $envOldEpoch));

        self::assertSame('warmed', $r1->status);
        self::assertSame(2, $r1->warmedPages); // /delivery and /promo
        self::assertSame('skipped_stale_generation', $r2->status);
        self::assertSame(0, $r2->warmedPages);
        self::assertSame('skipped_stale_generation', $r3->status);
        self::assertSame('skipped_stale_epoch', $r4->status);
        self::assertSame(0, $r4->warmedPages);

        // Head NEVER moved by worker and visible page is still g3 (limit=10)!
        self::assertSame(3, (int) $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A])['rows'][0]['generation']);
        $promo = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
        self::assertSame(3, $promo['generation']);
        self::assertSame(10, $promo['blocks'][0]['data']['limit']);
        self::assertTrue($promo['cacheHit']);
    }
}
