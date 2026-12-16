<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Publication\ExtensionDisplay;
use App\Publication\HideExtension;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Data\Data\DataScope;
use CoreX\Messaging\Contracts\MessageContractRegistry;
use CoreX\Messaging\Data\MessageContract;
use CoreX\Messaging\Enums\MessageClass;
use CoreX\Messaging\Enums\PiiClass;
use CoreX\Messaging\Exceptions\InvalidMessage;
use CoreX\Messaging\Exceptions\UnknownMessageContract;
use CoreX\Messaging\Internal\ArrayMessageContractRegistry;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Events\PublicationChanged;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\PublicationModule;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ContainsGrant;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Publication\PublicationTestCase;

require_once __DIR__.'/Publication/PublicationTestCase.php';

final class PublishGenerationTest extends PublicationTestCase
{
    public function testSchemaBoundariesPureCmsNoCommerzAndDisposableGuard(): void
    {
        // 1. Verify pinned schema-map.json exact keys & table ownership.
        $spec = json_decode((string) file_get_contents($this->repoRoot.'/packages/publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            ['id', 'package', 'name', 'version', 'scope', 'lifecycle', 'connection', 'drivers', 'requires', 'prerequisiteSets', 'migrations'],
            array_keys($spec),
        );
        $plan = $this->planPublicationStack();
        self::assertSame(
            ['pub_generations', 'pub_heads', 'pub_routes'],
            array_values(array_keys($plan->tableOwners, PublicationModule::SET_ID, true)),
        );

        // 2. Negative schema tests: tampered migration hash & disallowed set.
        $before = $this->dbSnapshot();
        $badSpec = $spec;
        $badSpec['migrations'][0]['sha256'] = str_repeat('0', 64);
        foreach ([
            'migration_hash_mismatch' => fn () => $this->planPublicationStack($badSpec),
            'disallowed_set' => fn () => $this->planPublicationStack(null, ['untrusted/extra:tenant']),
        ] as $expectedCode => $probe) {
            try {
                $probe();
                self::fail("Expected SchemaPlanException:{$expectedCode}");
            } catch (SchemaPlanException $e) {
                self::assertSame($expectedCode, $e->errorCode);
            }
            self::assertSame($before, $this->dbSnapshot());
        }

        // 3. Negative DisposableDatabaseGuard test (missing marker must fail closed).
        foreach (['control', 'pgsql'] as $connName) {
            $db = DB::connection($connName);
            try {
                (new DisposableDatabaseGuard('testing', '', [$db->getDatabaseName()]))
                    ->resetPublicSchema($db, $db->getDatabaseName());
                self::fail('Expected UnsafeDatabaseResetException for empty disposable marker');
            } catch (UnsafeDatabaseResetException $e) {
                self::assertSame('disposable_guard_marker', $e->errorCode);
            }
            self::assertSame($before, $this->dbSnapshot());
        }

        // 4. Pure CMS boundary: ZERO Commerz imports anywhere inside packages/publication/src!
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->repoRoot.'/packages/publication/src', \FilesystemIterator::SKIP_DOTS),
        );
        $checkedFiles = 0;
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            ++$checkedFiles;
            $src = (string) file_get_contents($file->getPathname());
            self::assertStringNotContainsString('Commerz\\', $src, 'Publication package must never import Commerz: '.$file->getPathname());
        }
        self::assertGreaterThan(10, $checkedFiles);
    }

    public function testManifestG42CanonicalHashAndCoreXMessageContractAndUnregisteredRejection(): void
    {
        // 1. Canonical JSON SHA-256 of educational fixture manifest-g42.json must match 04-publication.md exactly.
        $g42 = json_decode(
            (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/documents/manifest-g42.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            'b48044932d03dd92f82ac6dc2310bb972bc6bbeb2941dbc0e59633f9459d6492',
            CanonicalJson::hash($g42),
        );

        // 2. CoreX MessageContractRegistry has publication.changed v1 as IntegrationEvent, envelope v2 matches fixture!
        $registry = app(MessageContractRegistry::class);
        self::assertTrue($registry->has('publication.changed', 1));
        $contract = $registry->get('publication.changed', 1);
        self::assertSame('publication.changed.v1', $contract->id());
        self::assertSame(MessageClass::IntegrationEvent, $contract->class);
        self::assertSame(PiiClass::None, $contract->maxPiiClass);

        $expectedMsg = json_decode(
            (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/expected/publication-changed.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $epochHex = str_repeat('e', 64);
        $event = new PublicationChanged('i1', 's1', 'g41', 'g42', $expectedMsg['payload']['manifestHash']);
        $scope = new DataScope('t03', self::ACCOUNT, null, 'primary', 1, 'first', $epochHex, 'user', self::PUBLISHER);
        $envelope = $event->envelope(
            $scope,
            $expectedMsg['messageId'],
            $expectedMsg['correlationId'],
            new DateTimeImmutable('2026-12-16T10:00:00Z'),
        );
        self::assertSame('publication.changed.v1', $envelope->contract());
        self::assertSame(2, $envelope->envelopeVersion);
        self::assertSame($expectedMsg['source'], $envelope->source);
        self::assertSame($expectedMsg['subject'], $envelope->subjectData());
        self::assertSame($expectedMsg['correlationId'], $envelope->correlationId);
        $expectedPayload = $expectedMsg['payload'];
        $expectedPayload['restoreEpoch'] = $epochHex;
        ksort($expectedPayload);
        self::assertSame($expectedPayload, $envelope->payload->toArray());

        // 3. Negative: pure DomainEvent is rejected by CoreX MessageContract!
        try {
            new MessageContract(
                name: 'publication.changed',
                version: 1,
                class: MessageClass::DomainEvent,
                owner: PublicationModule::PACKAGE,
                maxPiiClass: PiiClass::None,
                channel: 'cms.publication',
            );
            self::fail('Expected InvalidMessage for DomainEvent contract');
        } catch (InvalidMessage $e) {
            self::assertStringContainsString('domain event', strtolower($e->getMessage()));
        }

        // 4. Negative: removing publication.changed from MessageContractRegistry aborts Publish atomically!
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(4);

        $candidate = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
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
            'sess-unreg',
        ));

        // Replace MessageContractRegistry with an empty registry (no publication.changed.v1).
        $this->app->instance(MessageContractRegistry::class, new ArrayMessageContractRegistry([]));
        $before = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($candidate, 'op-unreg'),
            ));
            self::fail('Expected UnknownMessageContract when publication.changed is not registered');
        } catch (UnknownMessageContract $e) {
            self::assertStringContainsString('publication.changed', $e->getMessage());
        }

        // Verify rollback on fresh PG connection (distinct PID): head remains NULL, 0 generations, 0 outbox rows!
        $obs = $this->readInFreshConnection('pub_generations');
        self::assertSame([], $obs['rows']);
        $obsOutbox = $this->readInFreshConnection('sys_outbox_messages');
        self::assertSame([], $obsOutbox['rows']);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testJ2PublishDeliveryWithRealGdGrantHtmlActiveOverridesAndIdempotentReplay(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);
        $media = $this->prepareRealGdGrant('upload-j2-f7', 'use-j2-delivery-intro-2');
        $grant = $media['grant'];

        // Verify before first publication: GET /media/{grant}/v1 returns 404 (not in active head!).
        $this->get(sprintf('https://a.test/media/%s/v%d', $grant->ref->id, $grant->ref->version))
            ->assertStatus(404);
        $this->get(sprintf('https://a.test/media/%s/original', $media['source']->fileId))
            ->assertStatus(404);

        // Publish g1 (equivalent of g40: delivery r7 without photo, promo r2, weekly w1=6, menu m1).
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
            'sess-j2',
        ));
        $g1Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'publish-40'),
        ));
        self::assertSame(1, $g1Receipt->generation);
        self::assertFalse($g1Receipt->replayed);

        // Guest sees r7 (default variant using themes/agency override!) and media grant still 404.
        $g1Page = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle(
            $this->siteA,
            Viewer::guest(),
            '/delivery',
            siteAlias: 's1',
        ));
        self::assertSame(200, $g1Page['status']);
        self::assertSame(1, $g1Page['generation']);
        self::assertSame('Выдача', $g1Page['blocks'][0]['data']['heading']);
        self::assertNull($g1Page['blocks'][0]['data']['image']);
        self::assertSame(4, $g1Page['blocks'][1]['data']['limit']);
        self::assertCount(4, $g1Page['blocks'][1]['data']['items']);
        // Active themes/agency/blocks/studio.pickup-points/default.blade.php rendered!
        self::assertStringContainsString('pickup--agency', $g1Page['html']);
        self::assertStringNotContainsString('data-flex-ref', $g1Page['html']);
        $this->get(sprintf('https://a.test/media/%s/v%d', $grant->ref->id, $grant->ref->version))
            ->assertStatus(404);

        // Now seal delivery r8 (with real uploaded fileRef + compact variant using projects/s1 override!).
        $r8Key = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(
                parentId: null,
                slug: 'delivery',
                seo: ['title' => 'Как получить заказ', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'intro-2',
                            type: 'core.text-media',
                            schemaVersion: 1,
                            variant: 'default',
                            overrides: [
                                'heading' => 'Как получить заказ',
                                'text' => 'Вход со двора.',
                                'image' => [
                                    'fileRef' => $media['source']->fileId,
                                    'alt' => 'Вывеска над входом',
                                    'decorative' => false,
                                ],
                            ],
                        ),
                        new Placement(
                            instance: 'front-7',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'compact',
                            preset: 'weekly',
                            overrides: ['collection' => 'city', 'limit' => 4],
                        ),
                    ]),
                ],
            ),
            sharedSections: ['weekly' => ['limit' => 6]],
        );

        // Track SQL writes to assert pub_*, sys_outbox_messages, sys_audit_log, mga_grants all run on ONE connection & transaction!
        $txQueries = [];
        $txConnections = [];
        DB::listen(static function ($q) use (&$txQueries, &$txConnections): void {
            if ($q->connectionName !== 'pgsql') {
                return;
            }
            if (preg_match('/\b(pub_generations|pub_heads|pub_routes|sys_outbox_messages|sys_audit_log|mga_grants)\b/i', $q->sql) === 1
                && preg_match('/^\s*(insert|update)\b/i', $q->sql) === 1) {
                $txQueries[] = ['sql' => $q->sql, 'txLevel' => $q->connection->transactionLevel()];
                $txConnections[] = spl_object_id($q->connection);
            }
        });

        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['delivery' => ['ru' => $r8Key->revision]],
                grants: [$grant],
            ),
            'sess-j2',
        ));
        self::assertSame(2, $g2Cand->nextGeneration);

        $publishInput = PublishInput::fromCandidate($g2Cand, 'publish-41');
        $g2Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            $publishInput,
        ));
        self::assertSame(2, $g2Receipt->generation);
        self::assertFalse($g2Receipt->replayed);

        // Every write ran inside an active transaction on the EXACT same connection object!
        self::assertNotEmpty($txQueries);
        foreach ($txQueries as $q) {
            self::assertGreaterThan(0, $q['txLevel'], 'Write outside transaction: '.$q['sql']);
        }
        self::assertCount(1, array_unique($txConnections), 'All publication/outbox/audit/grant writes must share one connection');
        $this->assertCleanScopeTickets();

        // Independent PG connection (distinct backend PID) sees head=2, 2 generations, 2 outbox events, audit row!
        $obsHead = $this->readInFreshConnection('pub_heads', ['site_id' => self::SITE_A]);
        self::assertSame(2, (int) $obsHead['rows'][0]['generation']);
        $obsOutbox = $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'publish-41']);
        self::assertCount(1, $obsOutbox['rows']);
        self::assertSame('publication.changed', $obsOutbox['rows'][0]['name']);
        self::assertSame(1, (int) $obsOutbox['rows'][0]['contract_version']);
        self::assertSame(2, (int) $obsOutbox['rows'][0]['envelope_version']);

        // Audit entry contains transition facts and ZERO preview tickets or private file paths.
        $auditRows = $this->readInFreshConnection('sys_audit_log', ['action' => 'publication.publish'])['rows'];
        self::assertCount(2, $auditRows);
        $auditJson = json_encode($auditRows[1], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('publish-41', $auditJson);
        self::assertStringNotContainsString('preview', $auditJson);
        self::assertStringNotContainsString('/tmp/', $auditJson);

        // Media endpoint now returns 200 through real ActiveImageUses -> ContainsGrant!
        $mediaResp = $this->get(sprintf('https://a.test/media/%s/v%d', $grant->ref->id, $grant->ref->version));
        $mediaResp->assertStatus(200);
        self::assertSame('image/jpeg', $mediaResp->headers->get('Content-Type'));
        self::assertSame('nosniff', $mediaResp->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $mediaResp->headers->get('Cache-Control'));
        self::assertSame($grant->sha256, hash('sha256', (string) $mediaResp->getContent()));
        // Site B cannot read site A's grant -> 404!
        $this->get(sprintf('https://b.test/media/%s/v%d', $grant->ref->id, $grant->ref->version))
            ->assertStatus(404);

        // Public page now shows r8 + image + active projects/s1/blocks/studio.pickup-points/compact.blade.php!
        $g2Page = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle(
            $this->siteA,
            Viewer::guest(),
            '/delivery',
            siteAlias: 's1',
        ));
        self::assertSame(200, $g2Page['status']);
        self::assertSame(2, $g2Page['generation']);
        self::assertSame('Как получить заказ', $g2Page['blocks'][0]['data']['heading']);
        self::assertSame(sprintf('/media/%s/v%d', $grant->ref->id, $grant->ref->version), $g2Page['blocks'][0]['data']['image']['src']);
        self::assertSame(960, $g2Page['blocks'][0]['data']['image']['width']);
        self::assertSame(640, $g2Page['blocks'][0]['data']['image']['height']);
        self::assertStringContainsString('pickup--compact', $g2Page['html']);
        self::assertStringContainsString('Как получить заказ', $g2Page['html']);
        self::assertStringNotContainsString('data-flex-ref', $g2Page['html']);

        // Exact idempotent replay AFTER losing CandidateStore (simulating lost response + cleared session)!
        app(CandidateStore::class)->clearAll();
        $replay = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            $publishInput,
        ));
        self::assertTrue($replay->replayed);
        self::assertSame($g2Receipt->generation, $replay->generation);
        self::assertSame($g2Receipt->eventId, $replay->eventId);
        self::assertSame($g2Receipt->manifestHash, $replay->manifestHash);
        // Zero second generation and zero second outbox message!
        self::assertCount(2, $this->readInFreshConnection('pub_generations')['rows']);
        self::assertCount(1, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'publish-41'])['rows']);

        // Conflicting input under same operationKey -> 409 idempotency_conflict, state unchanged!
        $beforeConflict = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new PublishInput(
                    operationKey: 'publish-41',
                    baseGeneration: 1,
                    revisions: ['delivery' => ['ru' => $revs['delivery']]], // different revision!
                    impactRef: $g2Cand->impactRef,
                    manifestRef: $g2Cand->candidateId,
                ),
            ));
            self::fail('Expected idempotency_conflict');
        } catch (PublicationException $e) {
            self::assertSame('idempotency_conflict', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
        self::assertSame($beforeConflict, $this->dbSnapshot());
    }

    public function testJ3SharedSectionImpact46To48To88DoublePlacementDetachedCopyAnd100LostEventReads(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        // Also add a page with TWO placements of `weekly` (one local=5, one shared) AND a detached copy (value=6, origin detachedFrom=weekly)
        // to prove: (a) two copies on one page count as 1 page with 2 occurrences, (b) detached copy stays 6 & enters impactHash!
        $doublePageRev = $this->sealDocument(
            'branches',
            NodeKind::Page,
            new PageBody(
                parentId: null,
                slug: 'branches',
                seo: ['title' => 'Филиалы', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'branch-a',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'compact',
                            preset: 'weekly',
                            overrides: ['collection' => 'city', 'limit' => 5],
                        ),
                        new Placement(
                            instance: 'branch-b',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'compact',
                            preset: 'weekly',
                            overrides: ['collection' => 'city'],
                        ),
                        new Placement(
                            instance: 'branch-detached',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'compact',
                            preset: null,
                            overrides: ['collection' => 'city', 'limit' => 6],
                            origin: ['detachedFrom' => 'weekly', 'sourceRevision' => 'w1'],
                        ),
                    ]),
                ],
            ),
            sharedSections: ['weekly' => ['limit' => 6]],
        );

        // Publish g1 (4/6 on delivery/promo, weekly w1=6).
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'branches' => ['ru' => $doublePageRev->revision],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
            ),
            'sess-j3',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'j3-g1'),
        ));

        // Warm cache on g1 for both /delivery and /promo!
        $warmDel = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        $warmPro = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
        self::assertSame([4, 6], [$warmDel['blocks'][1]['data']['limit'], $warmPro['blocks'][0]['data']['limit']]);
        self::assertNotEmpty(app(PageCache::class)->keys());

        // Save an UNPUBLISHED draft d8 ("Черновик") on /promo to verify it is NEVER promoted!
        $this->asEditorA(function (): void {
            $rows = new DocumentRows();
            $docKey = new DocumentKey($this->siteA, 'promo', 'ru');
            $existing = $rows->readDraft($this->siteA, $docKey);
            $nextVer = ($existing?->version ?? 0) + 1;
            $draft = new \FlexCMS\Content\Documents\DraftDocument(
                format: 1,
                schemaVersion: 1,
                kind: NodeKind::Page,
                key: $docKey,
                version: $nextVer,
                baseRevision: 1,
                body: new PageBody(
                    parentId: null,
                    slug: 'promo',
                    seo: ['title' => 'Черновик НЕ ПУБЛИКОВАТЬ', 'index' => true],
                    slots: ['main' => new Slot('main', [
                        new Placement('promo-2', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city']),
                    ])],
                ),
            );
            $rows->save(
                $this->siteA,
                $draft,
                new \FlexCMS\Content\Editing\DraftReceipt(
                    nodeId: 'promo',
                    locale: 'ru',
                    version: $nextVer,
                    baseRevision: 1,
                    operationKey: 'draft-unpub-d8',
                    inputHash: $draft->canonicalHash(),
                    documentHash: $draft->canonicalHash(),
                    replayed: false,
                ),
                $this->editorA->principalId(),
                $existing?->version ?? 0,
            );
        });

        // Seal weekly w2 (limit=8) and prepare g2 (with developer-locked branch-a limit=2!).
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['weekly' => ['ru' => $w2Key->revision]],
                lockedValuesByInstance: ['branch-a' => ['limit' => 2]],
            ),
            'sess-j3',
        ));

        // Verify CompareImpact counts:
        // - 3 linked pages (delivery, promo, branches), NOT 4 (two placements on branches = 1 page, 2 occurrences!).
        // - 4 total occurrences (delivery:1, promo:1, branches:2).
        // - 2 changed pages (promo, branches), 1 overridden page (delivery local=4).
        $weeklyImpact = $g2Cand->impact->sectionImpacts['weekly'];
        self::assertSame(3, $weeklyImpact['linkedPages']);
        self::assertSame(4, $weeklyImpact['linkedOccurrences']);
        self::assertSame(2, $weeklyImpact['changedPages']);
        self::assertSame(1, $weeklyImpact['overriddenPages']);

        // Verify exceptions contain local (/delivery), locked (branch-a), AND detached (branch-detached) with provenance!
        $reasons = array_column($g2Cand->impact->exceptions, 'reason');
        self::assertContains('local', $reasons);
        self::assertContains('locked', $reasons);
        self::assertContains('detached', $reasons);

        // Verify impactHash CHANGES if exceptions change (e.g. changing locked value changes impactHash)!
        $g2CandAlt = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['weekly' => ['ru' => $w2Key->revision]],
                lockedValuesByInstance: ['branch-a' => ['limit' => 3]],
            ),
            'sess-j3',
        ));
        self::assertNotSame($g2Cand->impact->impactHash, $g2CandAlt->impact->impactHash);

        // Commit g2 WITHOUT delivering/processing the outbox event (lost event + warmed g1 cache!).
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g2Cand, 'j3-g2'),
        ));

        // 100 consecutive reads of BOTH /delivery and /promo after commit with lost event & warmed g1 cache:
        // ALL 100 must see g2 (4 and 8 in PHP & HTML), Cache-Control: private, no-store, 0 stale 304, 0 "Черновик"!
        for ($i = 0; $i < 100; ++$i) {
            $d = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
            $p = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
            self::assertSame(200, $d['status']);
            self::assertSame(200, $p['status']);
            self::assertSame(2, $d['generation']);
            self::assertSame(2, $p['generation']);
            self::assertSame('private, no-store', $d['headers']['Cache-Control']);
            self::assertSame('private, no-store', $p['headers']['Cache-Control']);
            self::assertSame(4, $d['blocks'][1]['data']['limit']);
            self::assertCount(4, $d['blocks'][1]['data']['items']);
            self::assertSame(8, $p['blocks'][0]['data']['limit']);
            self::assertCount(8, $p['blocks'][0]['data']['items']);
            self::assertStringNotContainsString('Черновик', $p['html']);
            self::assertSame('Где получить', $p['seo']['title']);
        }

        // Detached copy on /branches stayed 6 even after weekly moved to 8!
        $bPage = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/branches', siteAlias: 's1'));
        self::assertSame(6, $bPage['blocks'][2]['data']['limit']);

        // Now reset local limit on /delivery (r9) and publish g3 -> 8/8!
        $r9Key = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(
                parentId: null,
                slug: 'delivery',
                seo: ['title' => 'Выдача', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement('intro-2', 'core.text-media', 1, 'default', null, ['heading' => 'Выдача', 'text' => 'Как найти пункт']),
                        new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city']),
                    ]),
                ],
            ),
            sharedSections: ['weekly' => ['limit' => 8]],
        );
        $g3Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 2, revisions: ['delivery' => ['ru' => $r9Key->revision]]),
            'sess-j3',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g3Cand, 'j3-g3'),
        ));

        $g3Del = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        $g3Pro = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
        self::assertSame([3, 8, 8], [$g3Del['generation'], $g3Del['blocks'][1]['data']['limit'], $g3Pro['blocks'][0]['data']['limit']]);
        self::assertCount(8, $g3Del['blocks'][1]['data']['items']);
    }

    public function testXDetachedReferenceCaughtByIndependentTraversalWithWarmedCache(): void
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
            'sess-x',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'x-g1'),
        ));

        // Warm cache on g1.
        $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
        self::assertNotEmpty(app(PageCache::class)->keys());

        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));

        // Corrupt cms_references: delete ONE back-reference row for `weekly` on `promo`!
        $deleted = DB::table('cms_references')
            ->where('installation_id', $this->siteA->installationId)
            ->where('site_id', $this->siteA->siteId)
            ->where('node_id', 'promo')
            ->where('kind', 'section')
            ->where('target', 'weekly')
            ->delete();
        self::assertSame(1, $deleted);

        $beforeMissing = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
                'sess-x',
            ));
            self::fail('Expected reference_index_mismatch on missing cms_references row');
        } catch (PublicationException $e) {
            self::assertSame('reference_index_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
            self::assertSame('missing_from_index', $e->details['firstMismatch']['kind']);
            self::assertSame('promo', $e->details['firstMismatch']['edge']['nodeId']);
            self::assertSame('weekly', $e->details['firstMismatch']['edge']['target']);
        }
        self::assertSame($beforeMissing, $this->dbSnapshot());

        // Rebuild references via Content owner, then inject an EXTRA duplicate row and prove it is ALSO caught!
        $promoKey = new RevisionKey(new DocumentKey($this->siteA, 'promo', 'ru'), $revs['promo']);
        $promoRev = (new DocumentRows())->read($this->siteA, $promoKey);
        $rebuiltRefs = (new \FlexCMS\Content\Documents\CollectReferences())->handle(
            $this->siteA,
            new ValidatedDocument($promoRev->toDraftDocument(0), $promoRev->documentHash),
            $promoKey,
        );
        (new DocumentRows())->rebuildReferences($this->siteA, $promoKey, $rebuiltRefs);

        // Insert an extra duplicate row in cms_references (ordinal 99).
        DB::table('cms_references')->insert([
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'node_id' => 'promo',
            'locale' => 'ru',
            'revision' => $revs['promo'],
            'ordinal' => 99,
            'kind' => 'section',
            'target' => 'weekly',
            'location' => json_encode(['slot' => 'main', 'instanceChain' => ['promo-2']], JSON_THROW_ON_ERROR),
            'field_id' => 'preset',
        ]);
        $beforeExtra = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
                'sess-x',
            ));
            self::fail('Expected reference_index_mismatch on extra duplicate cms_references row');
        } catch (PublicationException $e) {
            self::assertSame('reference_index_mismatch', $e->errorCode);
            self::assertSame('extra_in_index', $e->details['firstMismatch']['kind']);
            self::assertSame('promo', $e->details['firstMismatch']['edge']['nodeId']);
        }
        self::assertSame($beforeExtra, $this->dbSnapshot());

        // Rebuild cleanly -> parity restored, publish succeeds!
        (new DocumentRows())->rebuildReferences($this->siteA, $promoKey, $rebuiltRefs);
        $cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-x',
        ));
        self::assertSame('matched', $cand->impact->parity);
        self::assertSame($cand->impact->srcDigest, $cand->impact->idxDigest);
        $receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($cand, 'x-g2'),
        ));
        self::assertSame(2, $receipt->generation);
    }

    public function testNegativeGraphIntegrityDanglingLinksCyclesAndDuplicates(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(4);

        // 1. Dangling parent page.
        $orphanRev = $this->sealDocument(
            'orphan',
            NodeKind::Page,
            new PageBody('missing-parent', 'orphan', ['title' => 'Orphan', 'index' => true], ['main' => new Slot('main', [])]),
        );
        $this->assertPrepareRejected('dangling_parent', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['orphan' => ['ru' => $orphanRev->revision]],
        ));

        // 2. Page parent cycle (page-a -> page-b -> page-a).
        $pA = $this->sealDocument('page-a', NodeKind::Page, new PageBody('page-b', 'page-a', ['title' => 'A', 'index' => true], ['main' => new Slot('main', [])]));
        $pB = $this->sealDocument('page-b', NodeKind::Page, new PageBody('page-a', 'page-b', ['title' => 'B', 'index' => true], ['main' => new Slot('main', [])]));
        $this->assertPrepareRejected('page_cycle', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['page-a' => ['ru' => $pA->revision], 'page-b' => ['ru' => $pB->revision]],
        ));

        // 3. Section cycle (sec-a -> sec-b -> sec-a).
        $sA = $this->sealDocument('sec-a', NodeKind::Section, new SectionBody(['preset' => 'sec-b', 'limit' => 4]));
        $sB = $this->sealDocument('sec-b', NodeKind::Section, new SectionBody(['preset' => 'sec-a', 'limit' => 6]));
        $this->assertPrepareRejected('section_cycle', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['sec-a' => ['ru' => $sA->revision], 'sec-b' => ['ru' => $sB->revision]],
        ));

        // 4. Dangling menu link pointing to unpublished draft node.
        $badMenu = $this->sealDocument('bad-menu', NodeKind::Menu, new MenuBody([new InternalLink('Draft', 'unpublished-draft-node')]));
        $this->assertPrepareRejected('dangling_menu_target', 422, new ChangeSet(
            baseGeneration: null,
            revisions: [
                'delivery' => ['ru' => $revs['delivery']],
                'weekly' => ['ru' => $revs['weekly']],
                'bad-menu' => ['ru' => $badMenu->revision],
            ],
            snapshots: ['city' => $snap->toArray()],
        ));

        // 5. Dangling section reference on a page (preset not included in candidate).
        $this->assertPrepareRejected('dangling_section', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['delivery' => ['ru' => $revs['delivery']]], // missing `weekly` section!
        ));
    }

    public function testNegativeVersionMismatchSourceChangedMediaRevokedPermissionsAndRelease(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(4);
        $media = $this->prepareRealGdGrant('upload-neg-f8', 'use-neg-intro');

        // 1. Editor without publish right is rejected (403).
        $before = $this->dbSnapshot();
        try {
            $this->asEditorA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(
                    baseGeneration: null,
                    revisions: [
                        'delivery' => ['ru' => $revs['delivery']],
                        'weekly' => ['ru' => $revs['weekly']],
                    ],
                ),
                'sess-ed',
            ));
            self::fail('Expected 403 for editor without publish right');
        } catch (PublicationException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }
        self::assertSame($before, $this->dbSnapshot());

        // 2. Missing/unready media grant for referenced file -> 409 media_not_ready.
        $imgPage = $this->sealDocument(
            'img-page',
            NodeKind::Page,
            new PageBody(null, 'img-page', ['title' => 'Photo', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('p1', 'core.text-media', 1, 'default', null, [
                        'heading' => 'H',
                        'text' => 'T',
                        'image' => ['fileRef' => $media['source']->fileId, 'alt' => 'Alt', 'decorative' => false],
                    ]),
                ]),
            ]),
        );
        $this->assertPrepareRejected('media_not_ready', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['img-page' => ['ru' => $imgPage->revision]],
            grants: [], // no prepared grant!
        ));

        // 3. Unknown theme -> 422 theme_not_available (never falls back to arbitrary theme).
        $this->assertPrepareRejected('theme_not_available', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['delivery' => ['ru' => $revs['delivery']], 'weekly' => ['ru' => $revs['weekly']]],
            theme: 'nonexistent-theme',
        ));

        // 4. Studio Pickup snapshot mutated between PreparePublication and Publish -> 409 source_changed!
        $cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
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
            'sess-src',
        ));
        DB::table('cst_pickup_points')
            ->where('installation_id', $this->siteA->installationId)
            ->where('site_id', $this->siteA->siteId)
            ->where('id', 'info01')
            ->update(['title' => 'Изменено параллельно', 'version' => 2]);
        $beforeSrc = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($cand, 'op-src-changed'),
            ));
            self::fail('Expected 409 source_changed');
        } catch (PublicationException $e) {
            self::assertSame('source_changed', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
        self::assertSame($beforeSrc, $this->dbSnapshot());

        // Restore row & re-prepare fresh snapshot, then test C10 RestrictionJournal denial between Prepare and Publish!
        $freshSnap = $this->asPublisherA(fn () => app(\Studio\Pickup\Queries\PreparePointSnapshot::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new \Studio\Pickup\Queries\CollectionKey('c1', 12, null, 2),
            'r8',
        ));
        $imgCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: ['img-page' => ['ru' => $imgPage->revision]],
                grants: [$media['grant']],
                snapshots: ['city' => $freshSnap->toArray()],
            ),
            'sess-c10',
        ));

        // Record pending C10 restriction intent (unconfirmed intent ALREADY denies!) before Publish!
        $this->journal->intent($this->siteA, 'c10-block-photo', $media['grant']->useId);
        $beforeC10 = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($imgCand, 'op-c10-blocked'),
            ));
            self::fail('Expected C10 journal denial during Publish');
        } catch (PublicationException $e) {
            self::assertSame('unverified', $e->errorCode);
            self::assertSame(503, $e->httpStatus);
        }
        self::assertSame($beforeC10, $this->dbSnapshot());

        // 5. Permission revoked between PreparePublication and Publish -> 403 forbidden, head unchanged!
        $permCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'weekly' => ['ru' => $revs['weekly']],
                ],
                snapshots: ['city' => $freshSnap->toArray()],
            ),
            'sess-perm',
        ));
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::None));
        $beforePerm = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($permCand, 'op-perm-revoked'),
            ));
            self::fail('Expected 403 when publish right revoked between prepare and publish');
        } catch (PublicationException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }
        self::assertSame($beforePerm, $this->dbSnapshot());

        // Restore publish right -> publish g1 cleanly, then verify compatible release switch b1 -> b1-studio-1 keeps g1 manifest & assets!
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::Account));
        $permCand2 = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'delivery' => ['ru' => $revs['delivery']],
                    'weekly' => ['ru' => $revs['weekly']],
                ],
                snapshots: ['city' => $freshSnap->toArray()],
            ),
            'sess-compat',
        ));
        $g1 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($permCand2, 'op-compat-g1'),
        ));
        self::assertSame(1, $g1->generation);

        // Switch running code to compatible release b1-studio-1 WITHOUT re-publishing:
        // existing g1 manifest, releaseId='b1', and pinned assets remain intact and readable!
        $compatRegistry = $this->compileBlockRegistry('b1-studio-1', $this->workDir.'/release-b1-studio-1');
        $this->app->instance(BlockRegistry::class, $compatRegistry);
        $afterSwitch = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        self::assertSame(200, $afterSwitch['status']);
        self::assertSame(1, $afterSwitch['generation']);
        self::assertSame('b1', $afterSwitch['release']);
        self::assertSame('b1', $afterSwitch['pinnedManifestAssets']['releaseId']);
    }

    public function testNegativeHttpSecurityOrderBeforePayloadAndDeniedSiteLog(): void
    {
        $deniedSites = [];
        app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$deniedSites): void {
            if ($event->message === 'publication.denied') {
                self::assertArrayHasKey('site', $event->context);
                $deniedSites[] = [$event->context['operation'] ?? null, $event->context['site']];
            }
        });

        $invalidPayload = ['unexpected_key' => 'evil', 'revisions' => 'not-an-object'];
        $before = $this->dbSnapshot();

        // 1. Unknown domain -> 404 (NOT 422), site=null in publication.denied!
        $this->postJson('https://unknown.test/admin/publication/prepare', $invalidPayload)->assertStatus(404);
        $this->postJson('https://unknown.test/admin/publication/publish', $invalidPayload)->assertStatus(404);

        // 2. Unauthenticated on a.test -> 401 (NOT 422), site=SITE_A in publication.denied!
        $this->postJson('https://a.test/admin/publication/prepare', $invalidPayload)->assertStatus(401);
        $this->postJson('https://a.test/admin/publication/publish', $invalidPayload)->assertStatus(401);

        // 3. Cross-site user (editorB on a.test) -> 401 (rejected by SiteUserProvider before auth!), site=SITE_A!
        $this->sessionAs($this->editorB);
        $this->postJson('https://a.test/admin/publication/prepare', $invalidPayload)->assertStatus(401);

        // 4. Site A editor WITHOUT publish right -> 403 (NOT 422), site=SITE_A!
        $this->sessionAs($this->editorA);
        $this->postJson('https://a.test/admin/publication/prepare', $invalidPayload)->assertStatus(403);
        $this->postJson('https://a.test/admin/publication/publish', $invalidPayload)->assertStatus(403);

        // 5. Site A publisher WITH publish right & invalid payload -> NOW reaches payload validation -> 422!
        $this->sessionAs($this->publisherA);
        $resp422 = $this->postJson('https://a.test/admin/publication/prepare', $invalidPayload);
        $resp422->assertStatus(422);
        self::assertSame('application/problem+json', $resp422->headers->get('Content-Type'));
        self::assertSame('unknown_field', $resp422->json('code'));

        self::assertSame([
            ['publication.prepare', null],
            ['publication.publish', null],
            ['publication.prepare', self::SITE_A],
            ['publication.publish', self::SITE_A],
            ['publication.prepare', self::SITE_A],
            ['publication.prepare', self::SITE_A],
            ['publication.publish', self::SITE_A],
            ['publication.prepare', self::SITE_A],
        ], $deniedSites);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testNegativeRoutesJ4TwentyEntryMatrix100DescendantsAndReverseAlias(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(4);

        // Add home (/), cyrillic NFC page (/чай), and test reserved prefix/subtree negatives.
        $homeRev = $this->sealDocument('home', NodeKind::Page, new PageBody(null, 'home', ['title' => 'Главная', 'index' => true], ['main' => new Slot('main', [])]));
        $teaRev = $this->sealDocument('tea', NodeKind::Page, new PageBody(null, 'чай', ['title' => 'Чай', 'index' => true], ['main' => new Slot('main', [])]));

        // Negative 1: CMS page under reserved system prefix `/api` -> 409 reserved_prefix_conflict.
        $apiPage = $this->sealDocument('bad-api', NodeKind::Page, new PageBody(null, 'api', ['title' => 'Bad', 'index' => true], ['main' => new Slot('main', [])]));
        $this->assertPrepareRejected('reserved_prefix_conflict', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['bad-api' => ['ru' => $apiPage->revision]],
        ));

        // Negative 2: CMS page under reserved catalog subtree `/shop/new-product` (even for nonexistent product!) -> 409 reserved_subtree_conflict.
        $shopRoot = $this->sealDocument('shop-cms', NodeKind::Page, new PageBody(null, 'shop', ['title' => 'Shop', 'index' => true], ['main' => new Slot('main', [])]));
        $shopChild = $this->sealDocument('shop-new', NodeKind::Page, new PageBody('shop-cms', 'new-product', ['title' => 'New', 'index' => true], ['main' => new Slot('main', [])]));
        $this->assertPrepareRejected('reserved_subtree_conflict', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['shop-cms' => ['ru' => $shopRoot->revision], 'shop-new' => ['ru' => $shopChild->revision]],
            reservedSubtrees: ['/shop'],
        ));

        // Negative 3: Cross-locale externalPath collision -> 409 cross_locale_path_conflict.
        $enDelivery = $this->sealDocument('delivery-en', NodeKind::Page, new PageBody(null, 'delivery', ['title' => 'Delivery EN', 'index' => true], ['main' => new Slot('main', [])]), locale: 'en');
        try {
            (new CompileRoutes())->handle(
                $this->siteA,
                [],
                new RouteContributions(
                    generation: 1,
                    canonicalDomain: 'shop.example.test',
                    entries: [
                        new RouteContribution('ru', '/shared-path', 'cms.content', 'p1', 'canonical', true),
                        new RouteContribution('en', '/shared-path', 'cms.content', 'p2', 'canonical', true),
                    ],
                ),
            );
            self::fail('Expected cross_locale_path_conflict');
        } catch (PublicationException $e) {
            self::assertSame('cross_locale_path_conflict', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Negative 4: Explicit redirect cycle /catalog -> /shop -> /catalog -> 409 redirect_cycle.
        try {
            (new CompileRoutes())->handle(
                $this->siteA,
                [],
                new RouteContributions(
                    generation: 1,
                    canonicalDomain: 'shop.example.test',
                    entries: [
                        new RouteContribution('ru', '/catalog', 'store.catalog', 'cat-root', 'redirect', false, redirectToPath: '/shop'),
                        new RouteContribution('ru', '/shop', 'store.catalog', 'cat-root', 'redirect', false, redirectToPath: '/catalog'),
                    ],
                ),
            );
            self::fail('Expected redirect_cycle');
        } catch (PublicationException $e) {
            self::assertSame('redirect_cycle', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Negative 5: Catalog adapter entityId mismatch -> 409 catalog_entity_mismatch.
        $cupUuid = '00000000-0000-7000-8000-000000000100';
        $badAdapter = new FixtureCatalogUrlRoutes([
            'other-cup' => ['entityId' => $cupUuid, 'canonical' => 'other-cup', 'aliases' => []],
            'cup' => ['entityId' => '00000000-0000-7000-8000-000000000999', 'canonical' => 'cup', 'aliases' => []],
        ]);
        try {
            (new CompileRoutes())->handle(
                $this->siteA,
                [],
                new RouteContributions(
                    generation: 1,
                    canonicalDomain: 'shop.example.test',
                    entries: [
                        new RouteContribution('ru', '/shop/cup', 'store.catalog', $cupUuid, 'canonical', true, entityId: $cupUuid, entityType: 'product'),
                    ],
                    catalogAdapter: $badAdapter,
                ),
            );
            self::fail('Expected catalog_entity_mismatch');
        } catch (PublicationException $e) {
            self::assertSame('catalog_entity_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Build 100 catalog products: `cup` + 99 descendants (`item-001` .. `item-099`), plus retired alias `/old-cup`!
        $catalogData = [];
        $g1CatalogEntries = [
            new RouteContribution('ru', '/catalog', 'store.catalog', 'catalog-root', 'canonical', true),
        ];
        $g2CatalogEntries = [
            new RouteContribution('ru', '/shop', 'store.catalog', 'catalog-root', 'canonical', true),
        ];
        $g3RestoreCatalogEntries = [
            new RouteContribution('ru', '/catalog', 'store.catalog', 'catalog-root', 'canonical', true),
        ];

        for ($i = 0; $i < 100; ++$i) {
            $slug = $i === 0 ? 'cup' : sprintf('item-%03d', $i);
            $uuid = sprintf('00000000-0000-7000-8000-000000001%03d', $i);
            $aliases = $i === 0 ? ['old-cup'] : [];
            $catalogData[$slug] = ['entityId' => $uuid, 'canonical' => $slug, 'aliases' => $aliases];

            $g1CatalogEntries[] = new RouteContribution('ru', '/catalog/'.$slug, 'store.catalog', $uuid, 'canonical', true, entityId: $uuid, entityType: 'product');
            if ($i === 0) {
                $g1CatalogEntries[] = new RouteContribution('ru', '/old-cup', 'store.catalog', $uuid, 'redirect', false, entityId: $uuid, entityType: 'product');
            }

            $g2CatalogEntries[] = new RouteContribution('ru', '/shop/'.$slug, 'store.catalog', $uuid, 'canonical', true, entityId: $uuid, entityType: 'product');
            if ($i === 0) {
                $g2CatalogEntries[] = new RouteContribution('ru', '/old-cup', 'store.catalog', $uuid, 'redirect', false, entityId: $uuid, entityType: 'product');
            }

            $g3RestoreCatalogEntries[] = new RouteContribution('ru', '/catalog/'.$slug, 'store.catalog', $uuid, 'canonical', true, entityId: $uuid, entityType: 'product');
            if ($i === 0) {
                $g3RestoreCatalogEntries[] = new RouteContribution('ru', '/old-cup', 'store.catalog', $uuid, 'redirect', false, entityId: $uuid, entityType: 'product');
            }
        }
        $catalogAdapter = new FixtureCatalogUrlRoutes($catalogData);

        // Publish g1 (BEFORE move: /catalog + 100 descendants + /old-cup + /снято gone).
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'home' => ['ru' => $homeRev->revision],
                    'delivery' => ['ru' => $revs['delivery']],
                    'promo' => ['ru' => $revs['promo']],
                    'tea' => ['ru' => $teaRev->revision],
                    'weekly' => ['ru' => $revs['weekly']],
                    'main-menu' => ['ru' => $revs['menu']],
                ],
                snapshots: ['city' => $snap->toArray()],
                routeContributions: $g1CatalogEntries,
                reservedSubtrees: ['/catalog'],
                goneEntries: [['path' => '/снято', 'locale' => 'ru', 'owner' => 'cms.content', 'target' => 'removed-page']],
                canonicalDomain: 'shop.example.test',
                domainAliases: ['old.example.test'],
                catalogAdapter: $catalogAdapter,
            ),
            'sess-j4',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'j4-before-move'),
        ));

        // Verify g1 BEFORE move: /catalog = 200, /catalog/cup = 200, /old-cup = 301 -> /catalog/cup, /снято = 410!
        $beforeCat = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/catalog/cup', 'shop.example.test', canonicalDomainOverride: 'shop.example.test'));
        self::assertSame(200, $beforeCat['status']);
        $beforeOldCup = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/old-cup', 'shop.example.test', canonicalDomainOverride: 'shop.example.test'));
        self::assertSame([301, 'https://shop.example.test/catalog/cup'], [$beforeOldCup['status'], $beforeOldCup['location']]);

        // Publish g2 (AFTER move /catalog -> /shop for all 100 descendants!).
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: [],
                routeContributions: $g2CatalogEntries,
                reservedSubtrees: ['/shop'],
                canonicalDomain: 'shop.example.test',
                domainAliases: ['old.example.test'],
                catalogAdapter: $catalogAdapter,
            ),
            'sess-j4',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g2Cand, 'j4-after-move'),
        ));

        // Verify ALL 100 descendants moved cleanly with 0 lost targets & 0 gone entries in sitemap!
        $sitemapPaths = array_column($g2Cand->routeMap->sitemap, 'path');
        self::assertNotContains('/снято', $sitemapPaths);
        self::assertContains('/shop', $sitemapPaths);
        self::assertContains('/shop/cup', $sitemapPaths);
        self::assertContains('/shop/item-099', $sitemapPaths);
        self::assertSame(105, count($sitemapPaths)); // /, /delivery, /promo, /чай, /shop, + 100 products!

        // Verify ALL 20 J4 URL matrix entries AFTER move!
        $read = fn (string $uri, string $host = 'shop.example.test'): array => $this->asGuestA(
            fn () => app(ReadPublishedPage::class)->handle(
                $this->siteA,
                Viewer::guest(),
                $uri,
                $host,
                siteAlias: 's1',
                domainAliases: ['old.example.test'],
                canonicalDomainOverride: 'shop.example.test',
            ),
        );

        self::assertSame(200, $read('/')['status']);                                                                  // 1
        self::assertSame([200, 'https://shop.example.test/delivery'], [$read('/delivery')['status'], $read('/delivery')['canonical']]); // 2
        self::assertSame([301, 'https://shop.example.test/delivery'], [$read('/delivery/')['status'], $read('/delivery/')['location']]); // 3
        self::assertSame([200, 'https://shop.example.test/delivery'], [$read('/delivery?utm_source=fixture')['status'], $read('/delivery?utm_source=fixture')['canonical']]); // 4
        self::assertSame([301, 'https://shop.example.test/shop'], [$read('/catalog')['status'], $read('/catalog')['location']]); // 5
        self::assertSame([301, 'https://shop.example.test/shop/cup'], [$read('/catalog/cup')['status'], $read('/catalog/cup')['location']]); // 6
        self::assertSame(200, $read('/shop')['status']);                                                              // 7
        self::assertSame(200, $read('/shop/cup')['status']);                                                          // 8
        self::assertSame([301, 'https://shop.example.test/shop/cup'], [$read('/old-cup')['status'], $read('/old-cup')['location']]); // 9
        self::assertSame(400, $read('/shop//cup')['status']);                                                         // 10
        self::assertSame(400, $read('/shop%2Fcup')['status']);                                                        // 11
        self::assertSame(400, $read('/shop%252Fcup')['status']);                                                      // 12
        self::assertSame(404, $read('/admin')['status']); // 13: CMS has no /admin page (system panel owns /admin!)
        self::assertSame(404, $read('/api/v1/offers?ids=v1')['status']); // 14: CMS returns 404 for Store API path
        self::assertSame(404, $read('/черновик')['status']);                                                          // 15
        self::assertSame(410, $read('/снято')['status']);                                                             // 16
        self::assertSame(200, $read('/чай')['status']);                                                               // 17
        self::assertSame([301, 'https://shop.example.test/%D1%87%D0%B0%D0%B9'], [$read('/чаи%CC%86')['status'], $read('/чаи%CC%86')['location']]); // 18
        self::assertSame(404, $read('/en/delivery')['status']);                                                       // 19
        self::assertSame([301, 'https://shop.example.test/shop/cup'], [$read('/catalog/cup', 'old.example.test')['status'], $read('/catalog/cup', 'old.example.test')['location']]); // 20

        // Spot check descendant #99 single-hop redirect /catalog/item-099 -> /shop/item-099!
        self::assertSame([301, 'https://shop.example.test/shop/item-099'], [$read('/catalog/item-099')['status'], $read('/catalog/item-099')['location']]);

        // ReverseAlias: restore /catalog after /shop -> old /catalog redirect arc removed, single-hop 301 /shop -> /catalog, 0 loops!
        $g3Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 2,
                revisions: [],
                routeContributions: $g3RestoreCatalogEntries,
                reservedSubtrees: ['/catalog'],
                canonicalDomain: 'shop.example.test',
                domainAliases: ['old.example.test'],
                catalogAdapter: $catalogAdapter,
            ),
            'sess-j4',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g3Cand, 'j4-reverse-alias'),
        ));
        self::assertSame(200, $read('/catalog')['status']);
        self::assertSame(200, $read('/catalog/cup')['status']);
        self::assertSame([301, 'https://shop.example.test/catalog'], [$read('/shop')['status'], $read('/shop')['location']]);
        self::assertSame([301, 'https://shop.example.test/catalog/cup'], [$read('/shop/cup')['status'], $read('/shop/cup')['location']]);
        self::assertSame([301, 'https://shop.example.test/catalog/cup'], [$read('/old-cup')['status'], $read('/old-cup')['location']]);

        // Negative 6: PostgreSQL deferred constraint trigger `pub_routes_redirect_ck` rejects redirect without canonical target!
        $beforeTrigger = $this->dbSnapshot();
        $g4Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 3, revisions: [], routeContributions: $g3RestoreCatalogEntries, reservedSubtrees: ['/catalog'], canonicalDomain: 'shop.example.test', catalogAdapter: $catalogAdapter),
            'sess-j4-trig',
        ));
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($g4Cand, 'j4-broken-deferred-trigger'),
                afterOutboxHook: function (int $nextGen): void {
                    // Insert a redirect row with NO canonical target inside the same transaction to trigger deferred pub_routes_redirect_ck at COMMIT!
                    DB::statement(
                        "INSERT INTO pub_routes (installation_id, site_id, locale, generation, normalized_path, owner, target, kind, indexable)
                         VALUES (?, ?, 'ru', ?, '/dangling-redir', 'cms.content', 'nonexistent-target', 'redirect', false)",
                        [$this->siteA->installationId, $this->siteA->siteId, $nextGen],
                    );
                },
            ));
            self::fail('Expected PostgreSQL deferred constraint trigger missing_canonical (23514)');
        } catch (QueryException|\PDOException $e) {
            self::assertSame('23514', (string) $e->getCode());
            self::assertStringContainsString('missing_canonical', $e->getMessage());
        }
        // Entire transaction (pub_generations, pub_heads, pub_routes, sys_outbox_messages) rolled back cleanly!
        self::assertSame($beforeTrigger, $this->dbSnapshot());
    }

    public function testBRollbackWithCurrentPermissionsRevokedPhotoHistoryPreservedAndExtensionFallback(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);
        $media = $this->prepareRealGdGrant('upload-b-f7', 'use-b-intro');
        $grant = $media['grant'];

        // g1: delivery r7 (limit=4, no image), promo r2 (shared=6), weekly w1=6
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
                activeExtensions: [['package' => 'vendor/pickup-terms', 'blockType' => 'studio.pickup-points', 'grantVersion' => 1]],
            ),
            'sess-b',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'b-g1')));

        // g2: delivery r8 (with real grant + limit=4)
        $r8Key = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Как получить заказ', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Как получить заказ',
                        'text' => 'Вход со двора.',
                        'image' => ['fileRef' => $media['source']->fileId, 'alt' => 'Вывеска', 'decorative' => false],
                    ]),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city', 'limit' => 4]),
                ]),
            ]),
            sharedSections: ['weekly' => ['limit' => 6]],
        );
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['delivery' => ['ru' => $r8Key->revision]], grants: [$grant]),
            'sess-b',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g2Cand, 'b-g2')));

        // g3: weekly w2=8 -> delivery=4, promo=8
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g3Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 2, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-b',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g3Cand, 'b-g3')));

        $beforeState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        self::assertSame(4, $beforeState['blocks'][1]['data']['limit']);

        // g4: delivery r9 (reset local limit -> dirty state = 8/8!)
        $r9Key = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Как получить заказ', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Как получить заказ',
                        'text' => 'Вход со двора.',
                        'image' => ['fileRef' => $media['source']->fileId, 'alt' => 'Вывеска', 'decorative' => false],
                    ]),
                    new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city']),
                ]),
            ]),
            sharedSections: ['weekly' => ['limit' => 8]],
        );
        $g4Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 3, revisions: ['delivery' => ['ru' => $r9Key->revision]]),
            'sess-b',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g4Cand, 'b-g4')));

        $dirtyState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        self::assertNotSame($beforeState['blocks'][1]['data']['limit'], $dirtyState['blocks'][1]['data']['limit']);
        self::assertSame(8, $dirtyState['blocks'][1]['data']['limit']);

        // Rollback check 1: Revoked permission blocks rollback (403)!
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::None));
        try {
            $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new ChangeSet(baseGeneration: 4, revisions: ['delivery' => ['ru' => $revs['delivery']]], purpose: 'rollback'),
                'sess-b-rb',
            ));
            self::fail('Expected 403 on rollback when publish right revoked');
        } catch (PublicationException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus);
        }
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::Account));

        // Rollback check 2: Revoke photo gnt7 via T10 RevokeGrant -> 410 on /media, image omitted from /delivery,
        // AND rollback attempting to re-publish r8 with revoked photo MUST FAIL with 410 revoked!
        $this->asPublisherA(fn () => app(RevokeGrant::class)->handle($this->siteA, Viewer::authenticated($this->siteA), $grant->ref, 'change-revoke-gnt7'));
        $this->get(sprintf('https://a.test/media/%s/v%d', $grant->ref->id, $grant->ref->version))
            ->assertStatus(410);
        $afterRevokeRead = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        self::assertNull($afterRevokeRead['blocks'][0]['data']['image']);
        self::assertStringContainsString('Вход со двора.', $afterRevokeRead['html']);
        self::assertStringNotContainsString($media['source']->fileId, $afterRevokeRead['html']);

        $this->assertPrepareRejected('revoked', 410, new ChangeSet(
            baseGeneration: 4,
            revisions: ['delivery' => ['ru' => $r8Key->revision]],
            grants: [$grant],
            purpose: 'rollback',
        ));

        // Rollback check 3: Valid rollback restoring delivery to r7 (limit=4, without revoked photo) succeeds as NEW generation g5!
        // Preserves full generation history g1..g5, keeps weekly/w2=8 on /promo, restores limit=4 on /delivery (after == before)!
        $g5Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 4,
                revisions: ['delivery' => ['ru' => $revs['delivery']]],
                purpose: 'rollback',
            ),
            'sess-b-rb',
        ));
        $g5Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g5Cand, 'b-g5-rollback'),
        ));
        self::assertSame(5, $g5Receipt->generation);

        $afterState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        $promoState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', siteAlias: 's1'));
        self::assertSame($beforeState['blocks'][1]['data']['limit'], $afterState['blocks'][1]['data']['limit']); // 4 == 4!
        self::assertSame(8, $promoState['blocks'][0]['data']['limit']); // weekly/w2 preserved!
        self::assertCount(5, (new GenerationRows())->listGenerations($this->siteA)); // full history g1..g5 intact!
        // Revoked grant STILL returns 410 after rollback!
        $this->get(sprintf('https://a.test/media/%s/v%d', $grant->ref->id, $grant->ref->version))
            ->assertStatus(410);

        // Extension fallback handoff for T17: ExtAdmin (with ONLY extensions.disable, NO publish!) triggers HideExtension -> g6!
        $extDisplay = app(ExtensionDisplay::class);
        $extDisplay->setGrant($this->siteA, 'vendor/pickup-terms', true, 1, false);
        $g6Receipt = $this->asExtAdminA(fn () => app(HideExtension::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new FallbackRequest('vendor/pickup-terms', 5, 'ext-hide-1', 'sess-ext'),
        ));
        self::assertSame(6, $g6Receipt->generation);
        // Re-enabling grant in ExtensionDisplay does NOT automatically clear fallback in g6!
        $extDisplay->setGrant($this->siteA, 'vendor/pickup-terms', true, 1, false);
        $g6Page = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', siteAlias: 's1'));
        self::assertSame(6, $g6Page['generation']);
        self::assertTrue($g6Page['blocks'][1]['fallbackActive']);
        // And ContainsGrant still returns false for revoked grant / works via narrow port!
        $contains = $this->asGuestA(fn () => app(ContainsGrant::class)->handle($this->siteA, new PublishedGrantKey($grant->ref->id, $grant->ref->version)));
        self::assertFalse($contains);
    }

    private function assertPrepareRejected(string $expectedCode, int $expectedStatus, ChangeSet $changeSet): void
    {
        $before = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                $changeSet,
                'sess-neg',
            ));
            self::fail("Expected PublicationException:{$expectedCode} ({$expectedStatus})");
        } catch (PublicationException $e) {
            self::assertSame($expectedCode, $e->errorCode, $e->getMessage());
            self::assertSame($expectedStatus, $e->httpStatus, $e->getMessage());
        }
        self::assertSame($before, $this->dbSnapshot());
    }
}

/**
 * Test fixture adapter matching Commerz\Catalog\Routes\Contracts\UrlRoutes (forEntity, findCanonical, resolve)
 * without importing Commerz into pure CMS Publication (T11 S-boundary until T15).
 */
final readonly class FixtureCatalogUrlRoutes implements CatalogRouteAdapter
{
    /** @param array<string, array{entityId: string, canonical: string, aliases: list<string>}> $bySlug */
    public function __construct(private array $bySlug) {}

    public function forEntity(SiteScope $scope, string $entityType, string $entityId, string $locale): array
    {
        $out = [];
        foreach ($this->bySlug as $row) {
            if ($row['entityId'] !== $entityId) {
                continue;
            }
            $out[] = ['slug' => $row['canonical'], 'isCanonical' => true, 'entityId' => $row['entityId']];
            foreach ($row['aliases'] as $alias) {
                $out[] = ['slug' => $alias, 'isCanonical' => false, 'entityId' => $row['entityId']];
            }
        }

        return $out;
    }

    public function findCanonical(SiteScope $scope, string $entityType, string $entityId, string $locale): ?array
    {
        foreach ($this->bySlug as $row) {
            if ($row['entityId'] === $entityId) {
                return ['slug' => $row['canonical'], 'entityId' => $row['entityId']];
            }
        }

        return null;
    }

    public function resolve(SiteScope $scope, string $slug, string $locale): ?array
    {
        if (isset($this->bySlug[$slug])) {
            $row = $this->bySlug[$slug];

            return [
                'kind' => 'canonical',
                'slug' => $row['canonical'],
                'canonicalSlug' => $row['canonical'],
                'entityId' => $row['entityId'],
            ];
        }
        foreach ($this->bySlug as $row) {
            if (in_array($slug, $row['aliases'], true)) {
                return [
                    'kind' => 'redirect',
                    'slug' => $slug,
                    'canonicalSlug' => $row['canonical'],
                    'entityId' => $row['entityId'],
                ];
            }
        }

        return null;
    }
}
