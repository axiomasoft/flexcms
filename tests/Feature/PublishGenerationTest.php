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
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\Publication\CompareImpact;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\FallbackRequest;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Events\PublicationChanged;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\PrepareExtensionFallback;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\PublicationModule;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ContainsGrant;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\CompatibilityEntry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Tests\Feature\Publication\PublicationTestCase;

require_once __DIR__.'/Publication/PublicationTestCase.php';

final class PublishGenerationTest extends PublicationTestCase
{
    public function test_schema_boundaries_pure_cms_no_commerz_and_disposable_guard(): void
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
            $checkedFiles++;
            $src = (string) file_get_contents($file->getPathname());
            self::assertStringNotContainsString('Commerz\\', $src, 'Publication package must never import Commerz: '.$file->getPathname());
        }
        self::assertGreaterThan(10, $checkedFiles);
    }

    public function test_manifest_g42_canonical_hash_and_core_x_message_contract_and_unregistered_rejection(): void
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

    public function test_j2_publish_delivery_with_real_gd_grant_html_active_overrides_and_idempotent_replay(): void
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
            'a.test',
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
            'a.test',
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

        $j2BeforeSnap = $this->saveProtocolSnapshot('j2-g1-delivery-before', $g1Page['html']);
        $j2AfterSnap = $this->saveProtocolSnapshot('j2-g2-delivery-after', $g2Page['html']);
        $this->recordProtocol('j2_transitions', [
            'transitions' => [
                $this->extractImpactAudit($g1Cand, $g1Receipt),
                $this->extractImpactAudit($g2Cand, $g2Receipt),
            ],
            'snapshots' => [
                'before' => $j2BeforeSnap,
                'after' => $j2AfterSnap,
            ],
            'replayEventId' => $replay->eventId,
        ]);
    }

    public function test_j3_shared_section_impact46_to48_to88_double_placement_detached_copy_and100_lost_event_reads(): void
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
        $g1ReceiptJ3 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'j3-g1'),
        ));

        // Warm cache on g1 for both /delivery and /promo!
        $warmDel = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        $warmPro = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', 'a.test'));
        self::assertSame([4, 6], [$warmDel['blocks'][1]['data']['limit'], $warmPro['blocks'][0]['data']['limit']]);
        self::assertNotEmpty(app(PageCache::class)->keys());

        // Save an UNPUBLISHED draft d8 ("Черновик") on /promo to verify it is NEVER promoted!
        $this->asEditorA(function (): void {
            $rows = new DocumentRows;
            $docKey = new DocumentKey($this->siteA, 'promo', 'ru');
            $existing = $rows->readDraft($this->siteA, $docKey);
            $nextVer = ($existing?->version ?? 0) + 1;
            $draft = new DraftDocument(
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
                new DraftReceipt(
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
        $g2ReceiptJ3 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g2Cand, 'j3-g2'),
        ));

        // 100 consecutive REAL HTTP GET reads of BOTH /delivery and /promo after commit with lost event,
        // warmed g1 cache, AND conditional HTTP headers (If-None-Match / If-Modified-Since):
        // ALL 100 must return assertStatus(200) (0 stale 304!), Cache-Control: private, no-store,
        // full HTML with canonical, SEO title, menu, exact item counts (4 and 8), and 0 "Черновик"! (T11-R1-13 / T11-R1-16)
        $httpCondHeaders = [
            'If-None-Match' => '"stale-g1-etag"',
            'If-Modified-Since' => 'Wed, 21 Oct 2025 07:28:00 GMT',
        ];
        $httpReadCount = 0;
        $stale304Count = 0;
        for ($i = 0; $i < 100; $i++) {
            $dResp = $this->withHeaders($httpCondHeaders)->get('https://a.test/delivery');
            $pResp = $this->withHeaders($httpCondHeaders)->get('https://a.test/promo');
            if ($dResp->getStatusCode() === 304 || $pResp->getStatusCode() === 304) {
                $stale304Count++;
            }
            $dResp->assertStatus(200);
            $pResp->assertStatus(200);
            self::assertStringContainsString('no-store', (string) $dResp->headers->get('Cache-Control'));
            self::assertStringContainsString('private', (string) $dResp->headers->get('Cache-Control'));
            self::assertStringContainsString('no-store', (string) $pResp->headers->get('Cache-Control'));
            $dHtml = (string) $dResp->getContent();
            $pHtml = (string) $pResp->getContent();
            self::assertStringContainsString('<link rel="canonical" href="https://a.test/delivery">', $dHtml);
            self::assertStringContainsString('<link rel="canonical" href="https://a.test/promo">', $pHtml);
            self::assertSame(4, substr_count($dHtml, 'pickup__row'));
            self::assertSame(8, substr_count($pHtml, 'pickup__row'));
            self::assertStringNotContainsString('Черновик', $pHtml);
            self::assertStringContainsString('<title>Где получить</title>', $pHtml);
            $httpReadCount++;
        }
        self::assertSame(100, $httpReadCount);
        self::assertSame(0, $stale304Count);

        // Locked pin branch-a = 2, shared branch-b = 8, detached copy branch-detached = 6! (T11-R1-09)
        $bPage = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/branches', 'a.test'));
        self::assertSame(2, $bPage['blocks'][0]['data']['limit']);
        self::assertSame(8, $bPage['blocks'][1]['data']['limit']);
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
        $g3ReceiptJ3 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g3Cand, 'j3-g3'),
        ));

        $g3Del = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        $g3Pro = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', 'a.test'));
        self::assertSame([3, 8, 8], [$g3Del['generation'], $g3Del['blocks'][1]['data']['limit'], $g3Pro['blocks'][0]['data']['limit']]);
        self::assertCount(8, $g3Del['blocks'][1]['data']['items']);

        $j3G1DelSnap = $this->saveProtocolSnapshot('j3-g1-delivery-before', $warmDel['html']);
        $j3G1ProSnap = $this->saveProtocolSnapshot('j3-g1-promo-before', $warmPro['html']);
        $j3G2DelSnap = $this->saveProtocolSnapshot('j3-g2-delivery-after', $dHtml);
        $j3G2ProSnap = $this->saveProtocolSnapshot('j3-g2-promo-after', $pHtml);
        $j3G3DelSnap = $this->saveProtocolSnapshot('j3-g3-delivery-after', $g3Del['html']);
        $j3G3ProSnap = $this->saveProtocolSnapshot('j3-g3-promo-after', $g3Pro['html']);

        $this->recordProtocol('j3_http_100_reads', [
            'httpPairsExecuted' => $httpReadCount,
            'stale304Count' => $stale304Count,
            'g2ImpactHash' => $g2Cand->impact->impactHash,
            'g3ManifestHash' => $g3Cand->manifest->manifestHash,
            'g3DeliveryHtmlSha256' => $j3G3DelSnap['sha256'],
            'g3PromoHtmlSha256' => $j3G3ProSnap['sha256'],
            'snapshots' => [
                'g1DeliveryBefore' => $j3G1DelSnap,
                'g1PromoBefore' => $j3G1ProSnap,
                'g2DeliveryAfter' => $j3G2DelSnap,
                'g2PromoAfter' => $j3G2ProSnap,
                'g3DeliveryAfter' => $j3G3DelSnap,
                'g3PromoAfter' => $j3G3ProSnap,
            ],
            'transitions' => [
                $this->extractImpactAudit($g1Cand, $g1ReceiptJ3),
                $this->extractImpactAudit($g2Cand, $g2ReceiptJ3),
                $this->extractImpactAudit($g3Cand, $g3ReceiptJ3),
            ],
        ]);
    }

    public function test_x_detached_reference_caught_by_independent_traversal_with_warmed_cache(): void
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
        $g1ReceiptX = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'x-g1'),
        ));

        // Warm cache on g1.
        $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', 'a.test'));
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
        $promoRev = (new DocumentRows)->read($this->siteA, $promoKey);
        $rebuiltRefs = (new CollectReferences)->handle(
            $this->siteA,
            new ValidatedDocument($promoRev->toDraftDocument(0), $promoRev->documentHash),
            $promoKey,
        );
        (new DocumentRows)->rebuildReferences($this->siteA, $promoKey, $rebuiltRefs);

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
        (new DocumentRows)->rebuildReferences($this->siteA, $promoKey, $rebuiltRefs);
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

        $this->recordProtocol('x_index_parity', [
            'missingRowCaught' => 'reference_index_mismatch/missing_from_index',
            'extraRowCaught' => 'reference_index_mismatch/extra_in_index',
            'recoveredParity' => $cand->impact->parity,
            'graphPin' => $cand->impact->graphPin,
            'srcDigest' => $cand->impact->srcDigest,
            'idxDigest' => $cand->impact->idxDigest,
            'generation' => $receipt->generation,
            'transitions' => [
                $this->extractImpactAudit($g1Cand, $g1ReceiptX),
                $this->extractImpactAudit($cand, $receipt),
            ],
        ]);
    }

    public function test_negative_graph_integrity_dangling_links_cycles_and_duplicates(): void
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

        // 6. Dedicated duplicate_instance negative test (T11-R1-16): insert a revision row containing
        // two placements with identical instance ID `dup-1` and verify CompareImpact rejects with 422 duplicate_instance!
        $dupDoc = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->siteA, 'dup-page', 'ru'),
            version: 1,
            baseRevision: null,
            body: new PageBody(null, 'dup-page', ['index' => true, 'title' => 'Dup'], [
                'main' => new Slot('main', [
                    new Placement('dup-1', 'core.text-media', 1, 'default', null, ['text' => 'T1', 'heading' => 'A']),
                    new Placement('dup-1', 'core.text-media', 1, 'default', null, ['text' => 'T2', 'heading' => 'B']),
                ]),
            ]),
        );
        $dupJson = $dupDoc->canonicalJson('r1');
        $dupNormalized = DraftDocument::fromEnvelopeArray(
            $this->siteA,
            NodeKind::Page,
            json_decode($dupJson, true, flags: JSON_THROW_ON_ERROR),
            0,
            1,
        );
        (new DocumentRows)->createNode($this->siteA, 'dup-page', NodeKind::Page);
        DB::table('cms_revisions')->insert([
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'node_id' => 'dup-page',
            'locale' => 'ru',
            'revision' => 1,
            'format' => 1,
            'schema_version' => 1,
            'document' => $dupNormalized->canonicalJson('r1'),
            'author_id' => $this->publisherA->principalId(),
            'source' => 'test-dup',
            'document_hash' => $dupNormalized->canonicalHash('r1'),
            'created_at' => now(),
        ]);
        $this->assertPrepareRejected('duplicate_instance', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['dup-page' => ['ru' => 1]],
        ));
    }

    public function test_negative_version_mismatch_source_changed_media_revoked_permissions_and_release(): void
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
        // Note (T11-R1-01): prepare a genuine grant bound to CONSUMER_IMG_PAGE / p1 / image!
        $imgPageMedia = $this->prepareRealGdGrant(
            uploadId: 'upload-neg-img-page',
            useId: 'use-neg-img-page-p1',
            consumer: self::CONSUMER_IMG_PAGE,
            instance: 'p1',
            slot: 'image',
            existingSource: $media['source'],
        );
        $freshSnap = $this->asPublisherA(fn () => app(PreparePointSnapshot::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new CollectionKey('c1', 12, null, 2),
            'r8',
        ));
        $imgCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: ['img-page' => ['ru' => $imgPage->revision]],
                grants: [$imgPageMedia['grant']],
                snapshots: ['city' => $freshSnap->toArray()],
            ),
            'sess-c10',
        ));

        // Record pending C10 restriction intent (unconfirmed intent ALREADY denies!) before Publish!
        $this->journal->intent($this->siteA, 'c10-block-photo', $imgPageMedia['grant']->useId);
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

        // Dedicated negative test: unknown release='missing-release' with valid theme='agency' -> 422 release_not_available (T11-R1-08 / T11-R1-16)!
        $this->assertPrepareRejected('release_not_available', 422, new ChangeSet(
            baseGeneration: 1,
            revisions: ['delivery' => ['ru' => $revs['delivery']]],
            theme: 'agency',
            release: 'missing-release',
        ));

        // Dedicated negative test: stale_base_generation (expecting baseGeneration=null when head=1) -> 409 (T11-R1-16)!
        $this->assertPrepareRejected('stale_base_generation', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['delivery' => ['ru' => $revs['delivery']], 'weekly' => ['ru' => $revs['weekly']]],
            snapshots: ['city' => $freshSnap->toArray()],
        ));

        // Switch running code to compatible release b1-studio-1 WITHOUT re-publishing:
        // existing g1 keeps its pinned b1 release views AND /assets/b1/... stylesheet URLs (ZERO /assets/b1-studio-1/!) (T11-R1-08)!
        $compatRegistry = $this->compileBlockRegistry('b1-studio-1', $this->workDir.'/release-b1-studio-1');
        $this->app->make(ReleaseStore::class)->register($compatRegistry);
        $this->app->instance(BlockRegistry::class, $compatRegistry);

        $afterSwitch = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        self::assertSame(200, $afterSwitch['status']);
        self::assertSame(1, $afterSwitch['generation']);
        self::assertSame('b1', $afterSwitch['release']);
        self::assertSame('b1', $afterSwitch['pinnedManifestAssets']['releaseId']);
        self::assertNotEmpty($afterSwitch['assets']['styles']);
        foreach ($afterSwitch['assets']['styles'] as $style) {
            $styleUrl = is_array($style) ? (string) ($style['publicPath'] ?? '') : (string) $style;
            self::assertStringStartsWith('/assets/b1/', $styleUrl, 'T11-R1-08: g1 styles must remain pinned to /assets/b1/ after switching active registry to b1-studio-1');
            self::assertStringNotContainsString('/assets/b1-studio-1/', $styleUrl);
        }
        self::assertStringContainsString('/assets/b1/', $afterSwitch['html']);
        self::assertStringNotContainsString('/assets/b1-studio-1/', $afterSwitch['html']);
    }

    public function test_negative_http_security_order_before_payload_and_denied_site_log(): void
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

    public function test_negative_routes_j4_twenty_entry_matrix100_descendants_and_reverse_alias(): void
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
            (new CompileRoutes)->handle(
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
            (new CompileRoutes)->handle(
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
            (new CompileRoutes)->handle(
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

        for ($i = 0; $i < 100; $i++) {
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
        $j4G1Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'j4-before-move'),
        ));

        // Verify g1 BEFORE move: /catalog = 200, /catalog/cup = 200, /old-cup = 301 -> /catalog/cup, /снято = 410!
        $beforeCat = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/catalog/cup', 'shop.example.test'));
        self::assertSame(200, $beforeCat['status']);
        $beforeOldCup = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/old-cup', 'shop.example.test'));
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
                releaseReservedSubtrees: true,
            ),
            'sess-j4',
        ));
        $j4G2Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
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
        // 13 & 14 (T11-R1-16.1): Direct HTTP probes for EXACT J4 rows 13 and 14 on both cms and store!
        // Row 13: GET /admin without session -> owned by Filament SitePanel (`filament.admin.home`, NOT CMS fallback!),
        // returns 403 {"error":"forbidden"} with Cache-Control: private, no-store and ZERO CMS page content;
        // GET /admin/login without session -> owned by Filament SitePanel (`filament.admin.auth.login`), returns 200 login form, ZERO CMS content!
        $adminMatchedRoute = app('router')->getRoutes()->match(Request::create('https://a.test/admin', 'GET'));
        self::assertSame('filament.admin.home', $adminMatchedRoute->getName(), 'GET /admin must be owned by Filament admin panel, not CMS fallback');
        self::assertFalse($adminMatchedRoute->isFallback);

        $adminResp = $this->get('https://a.test/admin');
        $adminResp->assertStatus(403);
        $adminResp->assertExactJson(['error' => 'forbidden']);
        self::assertStringContainsString('no-store', (string) $adminResp->headers->get('Cache-Control'));
        self::assertStringNotContainsString('Как получить заказ', (string) $adminResp->getContent());
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) $adminResp->getContent());

        $adminLoginRoute = app('router')->getRoutes()->match(Request::create('https://a.test/admin/login', 'GET'));
        self::assertSame('filament.admin.auth.login', $adminLoginRoute->getName());
        self::assertFalse($adminLoginRoute->isFallback);
        $adminLoginResp = $this->get('https://a.test/admin/login');
        $adminLoginResp->assertStatus(200);
        self::assertStringContainsString('action="/admin/login"', (string) $adminLoginResp->getContent());
        self::assertStringContainsString('login_key', (string) $adminLoginResp->getContent());
        self::assertStringNotContainsString('Как получить заказ', (string) $adminLoginResp->getContent());

        // Row 14: GET /api/v1/offers?ids=v1 -> direct HTTP probe on BOTH cms and store!
        // - CMS profile: permanent 404 (pure CMS has zero Storefront/Commerz), empty body, Cache-Control: private, no-store, /api prefix reserved.
        // - Store profile (at T11/M3 boundary): Storefront HTTP API (`packages/storefront` / `ListOffers`) is owned by T15 (M5);
        //   currently returns 404 with empty body & ZERO CMS leakage, and is explicitly marked deferred_to_T15 in protocol & handoff.
        $offersMatchedRoute = app('router')->getRoutes()->match(Request::create('https://a.test/api/v1/offers?ids=v1', 'GET'));
        self::assertTrue($offersMatchedRoute->isFallback, 'At T11 (M3), /api/v1/offers has no mounted Storefront route yet (CMS permanent 404; Store handler deferred to T15)');

        $offersResp = $this->get('https://a.test/api/v1/offers?ids=v1');
        $offersResp->assertStatus(404);
        self::assertSame('', (string) $offersResp->getContent());
        self::assertStringContainsString('no-store', (string) $offersResp->headers->get('Cache-Control'));

        // Supplementary non-shadowing checks on existing mounted system routes (kept separate from J4 rows 13 & 14):
        $this->postJson('https://a.test/admin/publication/prepare', [])->assertStatus(401);
        $this->get('https://a.test/pages/delivery')->assertStatus(200);
        $this->get('https://a.test/api/pages/delivery')->assertStatus(200);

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
                releaseReservedSubtrees: true,
            ),
            'sess-j4',
        ));
        $j4G3Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g3Cand, 'j4-reverse-alias'),
        ));
        self::assertSame(200, $read('/catalog')['status']);
        self::assertSame(200, $read('/catalog/cup')['status']);
        self::assertSame([301, 'https://shop.example.test/catalog'], [$read('/shop')['status'], $read('/shop')['location']]);
        self::assertSame([301, 'https://shop.example.test/catalog/cup'], [$read('/shop/cup')['status'], $read('/shop/cup')['location']]);
        self::assertSame([301, 'https://shop.example.test/catalog/cup'], [$read('/old-cup')['status'], $read('/old-cup')['location']]);

        $this->recordProtocol('j4_system_routes', [
            'row13_get_admin_unauthenticated' => [
                'url' => 'GET https://a.test/admin',
                'status' => $adminResp->getStatusCode(),
                'matchedRouteName' => $adminMatchedRoute->getName(),
                'isFallback' => $adminMatchedRoute->isFallback,
                'owner' => 'App\\Bridge\\Admin\\SitePanel (Filament admin panel + RequireSite)',
                'body' => $adminResp->json(),
                'cacheControl' => (string) $adminResp->headers->get('Cache-Control'),
                'cmsContentLeaked' => false,
            ],
            'row13_get_admin_login' => [
                'url' => 'GET https://a.test/admin/login',
                'status' => $adminLoginResp->getStatusCode(),
                'matchedRouteName' => $adminLoginRoute->getName(),
                'isFallback' => $adminLoginRoute->isFallback,
                'owner' => 'App\\Bridge\\Admin\\SitePanel',
                'hasLoginForm' => str_contains((string) $adminLoginResp->getContent(), 'action="/admin/login"'),
                'cmsContentLeaked' => false,
            ],
            'row14_get_api_v1_offers' => [
                'url' => 'GET https://a.test/api/v1/offers?ids=v1',
                'profile' => $this->profile,
                'status' => $offersResp->getStatusCode(),
                'matchedRouteName' => $offersMatchedRoute->getName(),
                'isFallback' => $offersMatchedRoute->isFallback,
                'handlerBoundary' => $this->profile === 'cms'
                    ? 'Permanent 404 in pure CMS profile (zero Storefront/Commerz; /api prefix reserved against CMS fallback)'
                    : 'T11 (M3) verifies reserved /api prefix isolation and 404 non-CMS capture; Storefront HTTP GET /api/v1/offers handler (ListOffers) is implemented in T15 (M5)',
                'storeHandlerStatus' => $this->profile === 'cms' ? 'verified_permanent_404' : 'deferred_to_T15',
                'deferredTargetTask' => $this->profile === 'store' ? 'T15' : null,
                'deferredVersion' => $this->profile === 'store' ? (string) (getenv('CANDIDATE_SHA') ?: '') : null,
                'body' => (string) $offersResp->getContent(),
                'cacheControl' => (string) $offersResp->headers->get('Cache-Control'),
                'cmsContentLeaked' => false,
            ],
            'transitions' => [
                $this->extractImpactAudit($g1Cand, $j4G1Receipt),
                $this->extractImpactAudit($g2Cand, $j4G2Receipt),
                $this->extractImpactAudit($g3Cand, $j4G3Receipt),
            ],
        ]);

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

    public function test_b_rollback_with_current_permissions_revoked_photo_history_preserved_and_extension_fallback(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);
        $media = $this->prepareRealGdGrant('upload-b-f7', 'use-b-intro');
        $grant = $media['grant'];

        // Grant extension render permission for g1..g5 until HideExtension disables it in g6 (T11-R1-15).
        app(ExtensionDisplay::class)->setGrant($this->siteA, 'vendor/pickup-terms', true, 1, false);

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
        $g1ReceiptB = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g1Cand, 'b-g1')));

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
        $g2ReceiptB = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g2Cand, 'b-g2')));

        // g3: weekly w2=8 -> delivery=4, promo=8
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g3Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 2, revisions: ['weekly' => ['ru' => $w2Key->revision]]),
            'sess-b',
        ));
        $g3ReceiptB = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g3Cand, 'b-g3')));

        $beforeState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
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
        $g4ReceiptB = $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, Viewer::authenticated($this->siteA), PublishInput::fromCandidate($g4Cand, 'b-g4')));

        $dirtyState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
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
        $afterRevokeRead = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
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

        $afterState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        $promoState = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/promo', 'a.test'));
        self::assertSame($beforeState['blocks'][1]['data']['limit'], $afterState['blocks'][1]['data']['limit']); // 4 == 4!
        self::assertSame(8, $promoState['blocks'][0]['data']['limit']); // weekly/w2 preserved!
        self::assertCount(5, (new GenerationRows)->listGenerations($this->siteA)); // full history g1..g5 intact!
        // Before HideExtension: HTML contains extension pickup data!
        self::assertStringContainsString('Пункт на площади', $afterState['html']);
        self::assertStringContainsString('pickup--agency', $afterState['html']);

        // Revoked grant STILL returns 410 after rollback!
        $this->get(sprintf('https://a.test/media/%s/v%d', $grant->ref->id, $grant->ref->version))
            ->assertStatus(410);

        // T11-R1-15: PrepareExtensionFallback rejects package NOT present in published placements (422)!
        try {
            $this->asExtAdminA(fn () => app(PrepareExtensionFallback::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new FallbackRequest('vendor/nonexistent-ext', 5, 'ext-hide-bad', 'sess-ext'),
            ));
            self::fail('Expected 422 unknown_extension_package');
        } catch (PublicationException $e) {
            self::assertSame('unknown_extension_package', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }

        // Extension fallback handoff for T17: ExtAdmin (with ONLY extensions_disable, NO publish!) triggers HideExtension -> g6!
        $extDisplay = app(ExtensionDisplay::class);
        $extDisplay->setGrant($this->siteA, 'vendor/pickup-terms', true, 1, false);
        $hideReq = new FallbackRequest('vendor/pickup-terms', 5, 'ext-hide-1', 'sess-ext');
        $g6Receipt = $this->asExtAdminA(fn () => app(HideExtension::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            $hideReq,
        ));
        self::assertSame(6, $g6Receipt->generation);
        self::assertFalse($g6Receipt->replayed);

        // T11-R1-14: Repeating completed HideExtension with same operationKey & old expectedGeneration=5
        // returns exact original receipt without creating a 7th generation or second outbox event!
        $g6Replay = $this->asExtAdminA(fn () => app(HideExtension::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            $hideReq,
        ));
        self::assertTrue($g6Replay->replayed);
        self::assertSame($g6Receipt->generation, $g6Replay->generation);
        self::assertSame($g6Receipt->eventId, $g6Replay->eventId);
        self::assertSame($g6Receipt->revisions, $g6Replay->revisions);
        self::assertCount(6, (new GenerationRows)->listGenerations($this->siteA));
        self::assertCount(1, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'ext-hide-1'])['rows']);

        // T11-R1-15: Re-enabling grant in ExtensionDisplay does NOT clear fallback in g6,
        // AND rendered HTML uses host fallback presentation with ZERO extension items/data!
        $extDisplay->setGrant($this->siteA, 'vendor/pickup-terms', true, 1, false);
        $g6Page = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        self::assertSame(6, $g6Page['generation']);
        self::assertTrue($g6Page['blocks'][1]['fallbackActive']);
        self::assertSame('core.text-media', $g6Page['blocks'][1]['renderedBlockKey']);
        self::assertSame([], $g6Page['blocks'][1]['data']['items']);
        self::assertStringContainsString('Раздел временно недоступен', $g6Page['html']);
        self::assertStringNotContainsString('Пункт на площади', $g6Page['html']);
        self::assertStringNotContainsString('pickup--agency', $g6Page['html']);
        self::assertStringNotContainsString('pickup__row', $g6Page['html']);

        // And ContainsGrant still returns false for revoked grant / works via narrow port!
        $contains = $this->asGuestA(fn () => app(ContainsGrant::class)->handle($this->siteA, new PublishedGrantKey($grant->ref->id, $grant->ref->version)));
        self::assertFalse($contains);

        // Compute g6's OWN real ImpactReport via CompareImpact on the committed g6 & g5 manifests from pub_generations (never copy g5 fields, T11-R1-16.3)!
        $genRows = new GenerationRows;
        $g5Manifest = $genRows->load($this->siteA, new GenerationRef($this->siteA->installationId, $this->siteA->siteId, 5));
        $g6Manifest = $genRows->load($this->siteA, new GenerationRef($this->siteA->installationId, $this->siteA->siteId, 6));
        self::assertNotNull($g5Manifest);
        self::assertNotNull($g6Manifest);
        $docRows = new DocumentRows;
        $g5PinnedRevs = [];
        foreach ($g5Manifest->nodes as $nId => $locMap) {
            foreach ($locMap as $loc => $revNum) {
                $g5PinnedRevs[$nId][$loc] = $docRows->read($this->siteA, new RevisionKey(new DocumentKey($this->siteA, (string) $nId, (string) $loc), (int) $revNum));
            }
        }
        $g6PinnedRevs = [];
        foreach ($g6Manifest->nodes as $nId => $locMap) {
            foreach ($locMap as $loc => $revNum) {
                $g6PinnedRevs[$nId][$loc] = $docRows->read($this->siteA, new RevisionKey(new DocumentKey($this->siteA, (string) $nId, (string) $loc), (int) $revNum));
            }
        }
        $g6Impact = $this->asExtAdminA(fn () => app(CompareImpact::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new BeforeAfter(
                baseGeneration: 5,
                beforeRevisions: $g5PinnedRevs,
                afterRevisions: $g6PinnedRevs,
                lockedValuesByInstance: $g6Manifest->lockedValues,
                themeDefaultsByBlock: $g6Manifest->themeDefaults,
                sourceVersions: [
                    'fallbackPackage' => $hideReq->package.':'.$hideReq->fallbackVariant,
                    'release' => $g6Manifest->release,
                    'theme' => $g6Manifest->theme,
                ],
                verifyIndex: true,
            ),
        ));

        // Record per-generation N09 index traversal digests (graphPin/srcDigest/idxDigest/parity) on EVERY transition & rollback
        // PLUS full HTML snapshots before/dirty/after-rollback/fallback (T11-R1-16.3)!
        $auditsByGen = [
            1 => $this->extractImpactAudit($g1Cand, $g1ReceiptB),
            2 => $this->extractImpactAudit($g2Cand, $g2ReceiptB),
            3 => $this->extractImpactAudit($g3Cand, $g3ReceiptB),
            4 => $this->extractImpactAudit($g4Cand, $g4ReceiptB),
            5 => $this->extractImpactAudit($g5Cand, $g5Receipt),
            6 => $this->extractImpactAuditFromReport($g6Impact, $g6Receipt, 'extension_fallback'),
        ];
        $generationsWithDigests = [];
        foreach ((new GenerationRows)->listGenerations($this->siteA) as $row) {
            $genNum = (int) $row['generation'];
            $audit = $auditsByGen[$genNum] ?? [];
            $generationsWithDigests[] = $row + [
                'purpose' => $audit['purpose'] ?? 'publish',
                'graphPin' => $audit['graphPin'] ?? null,
                'srcDigest' => $audit['srcDigest'] ?? null,
                'idxDigest' => $audit['idxDigest'] ?? null,
                'srcEdgeCount' => $audit['srcEdgeCount'] ?? null,
                'idxEdgeCount' => $audit['idxEdgeCount'] ?? null,
                'coveredPairs' => $audit['coveredPairs'] ?? null,
                'parity' => $audit['parity'] ?? null,
            ];
        }

        $rbBeforeSnap = $this->saveProtocolSnapshot('rollback-g3-delivery-before', $beforeState['html']);
        $rbDirtySnap = $this->saveProtocolSnapshot('rollback-g4-delivery-dirty', $dirtyState['html']);
        $rbAfterSnap = $this->saveProtocolSnapshot('rollback-g5-delivery-after', $afterState['html']);
        $rbPromoSnap = $this->saveProtocolSnapshot('rollback-g5-promo-after', $promoState['html']);
        $rbFallbackSnap = $this->saveProtocolSnapshot('rollback-g6-delivery-fallback', $g6Page['html']);

        $this->recordProtocol('b_rollback_and_fallback', [
            'generations' => $generationsWithDigests,
            'beforeLimit' => $beforeState['blocks'][1]['data']['limit'],
            'dirtyLimit' => $dirtyState['blocks'][1]['data']['limit'],
            'afterRollbackLimit' => $afterState['blocks'][1]['data']['limit'],
            'fallbackHtmlSha256' => $rbFallbackSnap['sha256'],
            'hideExtensionReplayEventId' => $g6Replay->eventId,
            'snapshots' => [
                'g3Before' => $rbBeforeSnap,
                'g4Dirty' => $rbDirtySnap,
                'g5AfterRollback' => $rbAfterSnap,
                'g5Promo' => $rbPromoSnap,
                'g6Fallback' => $rbFallbackSnap,
            ],
        ]);
    }

    /**
     * T11-R1-16.3: Dedicated negative probe for invalidation of a previously valid release (`b1`):
     * 1. Publish g1 on valid release `b1` and prepare a follow-up candidate `candB1` on `b1` while still valid.
     * 2. Invalidate/revoke previously valid release `b1` in ReleaseStore (`security_revocation`).
     * 3. In-flight Publish of `candB1` -> 409 `release_invalidated` (DB/head/tickets unchanged).
     * 4. Fresh PreparePublication targeting `b1` -> 409 `release_invalidated` (DB/head/tickets unchanged).
     * 5. Rollback (`purpose: 'rollback'`) targeting `b1` -> 409 `release_invalidated` (DB/head/tickets unchanged).
     * 6. Tampered compiled release manifest on disk -> 409 `release_integrity_error` (DB/head/tickets unchanged).
     * 7. Release containing an incompatible template override (`compatible: false`, `view_contract_mismatch`) -> 409 `incompatible_release_override`.
     * 8. Publishing on a valid replacement release (`b1-studio-1`) succeeds cleanly as g2!
     */
    public function test_negative_release_invalidation_blocks_publish_and_rollback(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(6);

        // 1. Publish g1 on valid release `b1`.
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
                release: 'b1',
                theme: 'agency',
            ),
            'sess-rel-inv',
        ));
        $g1Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'rel-inv-g1'),
        ));
        self::assertSame(1, $g1Receipt->generation);

        // Prepare a follow-up candidate on `b1` while `b1` is STILL valid!
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $inFlightCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['weekly' => ['ru' => $w2Key->revision]],
                release: 'b1',
                theme: 'agency',
            ),
            'sess-rel-inv',
        ));

        // 2. Invalidate previously valid release `b1`!
        $this->app->make(ReleaseStore::class)->invalidate('b1', 'security_revocation');

        // 3. In-flight Publish of candidate prepared on `b1` MUST fail with 409 `release_invalidated`, DB/tickets unchanged!
        $beforeInFlight = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($inFlightCand, 'rel-inv-inflight'),
            ));
            self::fail('Expected 409 release_invalidated for in-flight publish on invalidated release b1');
        } catch (PublicationException $e) {
            self::assertSame('release_invalidated', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
        self::assertSame($beforeInFlight, $this->dbSnapshot());

        // 4. Fresh PreparePublication targeting invalidated `b1` MUST fail with 409 `release_invalidated`!
        $this->assertPrepareRejected('release_invalidated', 409, new ChangeSet(
            baseGeneration: 1,
            revisions: ['weekly' => ['ru' => $w2Key->revision]],
            release: 'b1',
            theme: 'agency',
        ));

        // 5. Rollback (`purpose: 'rollback'`) targeting invalidated `b1` MUST fail with 409 `release_invalidated`!
        $this->assertPrepareRejected('release_invalidated', 409, new ChangeSet(
            baseGeneration: 1,
            revisions: ['delivery' => ['ru' => $revs['delivery']]],
            release: 'b1',
            theme: 'agency',
            purpose: 'rollback',
        ));

        // 6. Physical release artifact tampering on a previously valid release (`b1-tampered`) -> 409 `release_integrity_error`!
        $tamperedRegistry = $this->compileBlockRegistry('b1-tampered', $this->workDir.'/release-b1-tampered');
        $this->app->make(ReleaseStore::class)->register($tamperedRegistry);
        file_put_contents($tamperedRegistry->assets->manifestFilePath(), '{"tampered":true}');
        $this->assertPrepareRejected('release_integrity_error', 409, new ChangeSet(
            baseGeneration: 1,
            revisions: ['weekly' => ['ru' => $w2Key->revision]],
            release: 'b1-tampered',
            theme: 'agency',
        ));

        // 7. Release with incompatible template override (`b1-studio-1` before fix) -> 409 `incompatible_release_override`!
        $replacementRegistry = $this->compileBlockRegistry('b1-studio-1', $this->workDir.'/release-b1-studio-1-inv');
        $incompatRegistry = new BlockRegistry(
            releaseId: $replacementRegistry->releaseId,
            baseRelease: $replacementRegistry->baseRelease,
            profile: $replacementRegistry->profile,
            blocks: $replacementRegistry->blocks,
            themes: $replacementRegistry->themes,
            projects: $replacementRegistry->projects,
            assets: $replacementRegistry->assets,
            compiledViews: $replacementRegistry->compiledViews,
            compatibility: [
                new CompatibilityEntry(
                    block: 'studio.pickup-points',
                    variant: 'compact',
                    owner: 'studio',
                    overridePath: 'projects/s1/blocks/studio.pickup-points/compact.blade.php',
                    baseRelease: 'b1',
                    basePath: 'blocks/PickupPoints/views/compact.blade.php',
                    baseHash: str_repeat('a', 64),
                    currentBaseHash: str_repeat('b', 64),
                    viewContract: 2,
                    compatible: false,
                    baseAvailable: true,
                    baseChanged: true,
                    requiresReview: true,
                    status: 'view_contract_mismatch',
                    reason: 'slot_contract_changed',
                    sourceDiff: [],
                    expectedInputs: [],
                    assets: [],
                ),
            ],
            rootMap: $replacementRegistry->rootMap,
            bladeCacheDir: $replacementRegistry->bladeCacheDir,
            checksum: $replacementRegistry->checksum,
        );
        $this->app->make(ReleaseStore::class)->register($incompatRegistry);
        $this->assertPrepareRejected('incompatible_release_override', 409, new ChangeSet(
            baseGeneration: 1,
            revisions: ['weekly' => ['ru' => $w2Key->revision]],
            release: 'b1-studio-1',
            theme: 'agency',
        ));

        // 8. Publishing forward on the valid compatible release (`b1-studio-1`) succeeds cleanly as g2!
        $this->app->make(ReleaseStore::class)->register($replacementRegistry);
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['weekly' => ['ru' => $w2Key->revision]],
                release: 'b1-studio-1',
                theme: 'agency',
            ),
            'sess-rel-inv',
        ));
        $g2Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g2Cand, 'rel-inv-g2-replacement'),
        ));
        self::assertSame(2, $g2Receipt->generation);
        $this->assertCleanScopeTickets();

        $this->recordProtocol('negative_release_invalidation', [
            'invalidatedRelease' => 'b1',
            'invalidationReason' => 'security_revocation',
            'initialPublish' => [
                'release' => 'b1',
                'generation' => $g1Receipt->generation,
                'indexAudit' => $this->extractImpactAudit($g1Cand, $g1Receipt),
            ],
            'inFlightPublishBlocked' => ['status' => 409, 'code' => 'release_invalidated', 'stateUnchanged' => true],
            'freshPrepareBlocked' => ['status' => 409, 'code' => 'release_invalidated', 'stateUnchanged' => true],
            'rollbackBlocked' => ['status' => 409, 'code' => 'release_invalidated', 'stateUnchanged' => true],
            'tamperedReleaseBlocked' => ['status' => 409, 'code' => 'release_integrity_error', 'stateUnchanged' => true],
            'incompatibleOverrideBlocked' => ['status' => 409, 'code' => 'incompatible_release_override', 'stateUnchanged' => true],
            'validReplacementPublished' => [
                'release' => 'b1-studio-1',
                'generation' => $g2Receipt->generation,
                'indexAudit' => $this->extractImpactAudit($g2Cand, $g2Receipt),
            ],
            'transitions' => [
                $this->extractImpactAudit($g1Cand, $g1Receipt),
                $this->extractImpactAudit($g2Cand, $g2Receipt),
            ],
        ]);
    }

    /**
     * T11-R1-01 & T11-R1-02:
     * - Grant prepared for delivery/intro-2/image is rejected when used on img-page/p1/image (409 grant_use_mismatch).
     * - Extra unused grant with no matching placement is rejected (409 grant_use_mismatch).
     * - Two distinct grants for the SAME fileRef on two placements render separately with their own URLs.
     * - Unbinding RestrictionJournal fails closed (503 journal_unavailable) on Prepare, Publish, and Read.
     * - Journal unavailable (503), stale epoch (503), and released_at (409) all block Prepare/Publish.
     */
    public function test_r2_media_grant_identity_and_mandatory_restriction_journal(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(4);

        // Prepare grant #1 bound strictly to CONSUMER_DELIVERY / intro-2 / image.
        $media1 = $this->prepareRealGdGrant('upload-r2-01', 'use-r2-delivery-intro-2', self::CONSUMER_DELIVERY, 'intro-2', 'image');
        $grant1 = $media1['grant'];

        // 1. T11-R1-01: Using delivery/intro-2 grant on img-page/p1/image MUST fail BEFORE CAS!
        $imgPage = $this->sealDocument(
            'img-page',
            NodeKind::Page,
            new PageBody(null, 'img-page', ['title' => 'Photo Page', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('p1', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Photo',
                        'text' => 'Mismatch placement',
                        'image' => ['fileRef' => $media1['source']->fileId, 'alt' => 'Alt', 'decorative' => false],
                    ]),
                ]),
            ]),
        );
        $this->assertPrepareRejected('grant_use_mismatch', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['img-page' => ['ru' => $imgPage->revision]],
            grants: [$grant1],
        ));

        // 2. T11-R1-01: Passing an extra grant when page has NO image placement MUST fail BEFORE CAS!
        $this->assertPrepareRejected('grant_use_mismatch', 409, new ChangeSet(
            baseGeneration: null,
            revisions: [
                'delivery' => ['ru' => $revs['delivery']],
                'weekly' => ['ru' => $revs['weekly']],
            ],
            snapshots: ['city' => $snap->toArray()],
            grants: [$grant1],
        ));

        // 3. T11-R1-01: Two distinct grants for the SAME fileRef on two placements (intro-2 and intro-3)
        // must both be preserved in manifest and rendered separately without collapsing!
        $media2 = $this->prepareRealGdGrant(
            uploadId: 'upload-r2-01-b',
            useId: 'use-r2-delivery-intro-3',
            consumer: self::CONSUMER_DELIVERY,
            instance: 'intro-3',
            slot: 'image',
            existingSource: $media1['source'],
        );
        $grant2 = $media2['grant'];
        self::assertNotSame($grant1->ref->id, $grant2->ref->id);

        $twoImgPage = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Два фото', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('intro-2', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Фото 1',
                        'text' => 'Первое размещение',
                        'image' => ['fileRef' => $media1['source']->fileId, 'alt' => 'Alt 1', 'decorative' => false],
                    ]),
                    new Placement('intro-3', 'core.text-media', 1, 'default', null, [
                        'heading' => 'Фото 2',
                        'text' => 'Второе размещение',
                        'image' => ['fileRef' => $media1['source']->fileId, 'alt' => 'Alt 2', 'decorative' => false],
                    ]),
                ]),
            ]),
        );

        // Providing only grant1 when TWO placements reference the same fileRef MUST fail!
        $this->assertPrepareRejected('media_not_ready', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
            grants: [$grant1],
        ));

        // Providing BOTH placement-bound grants succeeds and renders BOTH distinct grant URLs!
        $candBoth = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
                grants: [$grant1, $grant2],
            ),
            'sess-r2-01',
        ));
        self::assertCount(2, $candBoth->manifest->grants);
        foreach ($candBoth->manifest->grants as $mg) {
            self::assertArrayHasKey('consumer', $mg);
            self::assertArrayHasKey('locationHash', $mg);
            self::assertSame(self::CONSUMER_DELIVERY, $mg['consumer']);
        }
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($candBoth, 'r2-01-two-grants'),
        ));

        $renderedBoth = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        $url1 = sprintf('/media/%s/v%d', $grant1->ref->id, $grant1->ref->version);
        $url2 = sprintf('/media/%s/v%d', $grant2->ref->id, $grant2->ref->version);
        self::assertSame($url1, $renderedBoth['blocks'][0]['data']['image']['src']);
        self::assertSame($url2, $renderedBoth['blocks'][1]['data']['image']['src']);
        self::assertStringContainsString($url1, $renderedBoth['html']);
        self::assertStringContainsString($url2, $renderedBoth['html']);

        // 4. T11-R1-02: Removing RestrictionJournal binding fails closed (503) on Prepare, Publish, AND Read!
        $candBeforeUnbind = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
            ),
            'sess-r2-02-pub',
        ));

        $savedJournal = $this->journal;
        $this->app->offsetUnset(RestrictionJournal::class);
        try {
            $this->assertPrepareRejected('journal_unavailable', 503, new ChangeSet(
                baseGeneration: 1,
                revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
            ));

            $beforeUnboundPub = $this->dbSnapshot();
            try {
                $this->asPublisherA(fn () => app(Publish::class)->handle(
                    $this->siteA,
                    Viewer::authenticated($this->siteA),
                    PublishInput::fromCandidate($candBeforeUnbind, 'r2-02-unbound-pub'),
                ));
                self::fail('Expected 503 journal_unavailable on Publish without RestrictionJournal');
            } catch (PublicationException $e) {
                self::assertSame('journal_unavailable', $e->errorCode);
                self::assertSame(503, $e->httpStatus);
            }
            self::assertSame($beforeUnboundPub, $this->dbSnapshot());

            // Read without RestrictionJournal omits images (fail closed)!
            $readNoJournal = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
            self::assertNull($readNoJournal['blocks'][0]['data']['image']);
            self::assertNull($readNoJournal['blocks'][1]['data']['image']);
        } finally {
            $this->app->scoped(RestrictionJournal::class, static fn () => $savedJournal);
        }

        // 5. T11-R1-02: Journal unavailable -> 503 unverified.
        $this->journal->available = false;
        try {
            $this->assertPrepareRejected('unverified', 503, new ChangeSet(
                baseGeneration: 1,
                revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
            ));
        } finally {
            $this->journal->available = true;
        }

        // 6. T11-R1-02: Journal stale epoch -> 503 unverified.
        $this->journal->failEpoch = true;
        try {
            $this->assertPrepareRejected('unverified', 503, new ChangeSet(
                baseGeneration: 1,
                revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
            ));
        } finally {
            $this->journal->failEpoch = false;
        }

        // 7. T11-R1-02 & T11-R1-16: Released grant (`released_at IS NOT NULL`) -> 409 released on Prepare/Publish and omitted on Read!
        DB::table('mga_grants')
            ->where('installation_id', $this->siteA->installationId)
            ->where('site_id', $this->siteA->siteId)
            ->where('grant_id', $grant1->ref->id)
            ->update(['released_at' => now()]);
        $this->assertPrepareRejected('released', 409, new ChangeSet(
            baseGeneration: 1,
            revisions: ['delivery' => ['ru' => $twoImgPage->revision]],
        ));
        $readReleased = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/delivery', 'a.test'));
        self::assertNull($readReleased['blocks'][0]['data']['image']);
        self::assertSame($url2, $readReleased['blocks'][1]['data']['image']['src']);
    }

    /**
     * T11-R1-03 & T11-R1-04:
     * - Publisher with Scope::Own is rejected (403) when publishing OR rolling back a document authored by another user (editorA).
     * - Publisher with Scope::Dept (unsupported record mapping) fails closed (403).
     * - Calling PHP ReadPublishedPage with siteA SiteScope inside siteB context is rejected (404 hidden).
     * - Reflection asserts ReadPublishedPage::handle has NO pinnedGenerationOverride/siteAlias/domainAliases/canonicalDomainOverride parameters.
     */
    public function test_r2_per_document_scope_own_and_reader_context_isolation(): void
    {
        // T11-R1-04: Reflection proof that test-only override parameters were removed from production ReadPublishedPage API!
        $refMethod = new \ReflectionMethod(ReadPublishedPage::class, 'handle');
        $paramNames = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $refMethod->getParameters());
        self::assertSame(['scope', 'viewer', 'rawUri', 'requestHost'], $paramNames);

        // Seal one page authored by publisherA (own) and one page authored by editorA (foreign to publisherA).
        $ownPage = $this->sealDocumentAs(
            $this->publisherA,
            'own-page',
            NodeKind::Page,
            new PageBody(null, 'own-page', ['title' => 'Своя страница', 'index' => true], ['main' => new Slot('main', [])]),
        );
        $foreignPageV1 = $this->sealDocumentAs(
            $this->editorA,
            'foreign-page',
            NodeKind::Page,
            new PageBody(null, 'foreign-page', ['title' => 'Чужая v1', 'index' => true], ['main' => new Slot('main', [])]),
        );
        $foreignPageV2 = $this->sealDocumentAs(
            $this->editorA,
            'foreign-page',
            NodeKind::Page,
            new PageBody(null, 'foreign-page', ['title' => 'Чужая v2', 'index' => true], ['main' => new Slot('main', [])]),
        );

        // Publish g1 with Scope::Account so we can also test rollback under Scope::Own.
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'own-page' => ['ru' => $ownPage->revision],
                    'foreign-page' => ['ru' => $foreignPageV1->revision],
                ],
            ),
            'sess-own-g1',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'own-g1'),
        ));

        // T11-R1-04: Inside siteB context, calling ReadPublishedPage with siteA scope MUST fail with 404 hidden!
        try {
            $this->asGuestB(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/own-page', 'a.test'));
            self::fail('Expected 404 hidden when ReadPublishedPage receives mismatched SiteScope');
        } catch (PublicationException $e) {
            self::assertSame('hidden', $e->errorCode);
            self::assertSame(404, $e->httpStatus);
        }

        // T11-R1-03: Restrict publisherA's `publish` right to Scope::Own!
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::Own));

        // 1. Publishing a foreign document (authored by editorA) under Scope::Own -> 403 forbidden!
        $this->assertPrepareRejected('forbidden', 403, new ChangeSet(
            baseGeneration: 1,
            revisions: ['foreign-page' => ['ru' => $foreignPageV2->revision]],
            purpose: 'publish',
        ));

        // 2. Rolling back a foreign document under Scope::Own -> 403 forbidden!
        $this->assertPrepareRejected('forbidden', 403, new ChangeSet(
            baseGeneration: 1,
            revisions: ['foreign-page' => ['ru' => $foreignPageV1->revision]],
            purpose: 'rollback',
        ));

        // 3. Publishing own document under Scope::Own succeeds!
        $ownPageV2 = $this->sealDocumentAs(
            $this->publisherA,
            'own-page',
            NodeKind::Page,
            new PageBody(null, 'own-page', ['title' => 'Своя v2', 'index' => true], ['main' => new Slot('main', [])]),
        );
        $ownCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(baseGeneration: 1, revisions: ['own-page' => ['ru' => $ownPageV2->revision]]),
            'sess-own-ok',
        ));
        $g2 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($ownCand, 'own-g2'),
        ));
        self::assertSame(2, $g2->generation);

        // 4. Restricted scope without record mapping (Scope::Dept) -> 403 forbidden even on own document!
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::Dept));
        $this->assertPrepareRejected('forbidden', 403, new ChangeSet(
            baseGeneration: 2,
            revisions: ['own-page' => ['ru' => $ownPage->revision]],
            purpose: 'rollback',
        ));
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->publisherRoleId, SitesModule::NODE, 'publish', Scope::Account));
    }

    /**
     * T11-R1-06 & T11-R1-07:
     * - Tampering items[0].title in a valid snapshot while preserving original sourceDigest fails with 409 source_changed.
     * - Publishing a page with studio.pickup-points WITHOUT snapshot `city` fails with 422 missing_snapshot.
     * - HTTP POST /admin/publication/prepare forwards `snapshots` and stores candidate in shared TTL cache bound to server session;
     *   a BRAND NEW independent Laravel app boot with the SAME session cookie confirms POST /admin/publication/publish (200);
     *   a DIFFERENT session cookie is rejected with 409 candidate_session_mismatch!
     */
    public function test_r2_candidate_survives_two_independent_laravel_boots_and_http_snapshots(): void
    {
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(6);

        // 1. T11-R1-07: Tamper items[0].title while keeping original sourceDigest -> 409 source_changed!
        $tampered = $snap->toArray();
        $tampered['items'][0]['title'] = 'Подменённый пункт выдачи';
        $this->assertPrepareRejected('source_changed', 409, new ChangeSet(
            baseGeneration: null,
            revisions: [
                'delivery' => ['ru' => $revs['delivery']],
                'promo' => ['ru' => $revs['promo']],
                'weekly' => ['ru' => $revs['weekly']],
                'main-menu' => ['ru' => $revs['menu']],
            ],
            snapshots: ['city' => $tampered],
        ));

        // 2. T11-R1-07: Omitting required snapshot `city` for studio.pickup-points -> 422 missing_snapshot!
        $this->assertPrepareRejected('missing_snapshot', 422, new ChangeSet(
            baseGeneration: null,
            revisions: [
                'delivery' => ['ru' => $revs['delivery']],
                'weekly' => ['ru' => $revs['weekly']],
            ],
            snapshots: [],
        ));

        // 3. T11-R1-06 & T11-R1-07: Two COMPLETELY INDEPENDENT Laravel app boots sharing file cache + file session!
        $sharedCacheDir = $this->workDir.'/shared-pub-cache';
        $sharedSessionDir = $this->workDir.'/shared-pub-sessions';
        mkdir($sharedCacheDir, 0777, true);
        mkdir($sharedSessionDir, 0777, true);

        $configureSharedStores = function (Application $app) use ($sharedCacheDir, $sharedSessionDir): void {
            $app['config']->set('cache.stores.pub_shared_file', [
                'driver' => 'file',
                'path' => $sharedCacheDir,
            ]);
            $app['config']->set('publication.candidate_cache_store', 'pub_shared_file');
            $app['config']->set('session.driver', 'file');
            $app['config']->set('session.files', $sharedSessionDir);
            $app->forgetInstance('session');
            $app->forgetInstance('session.store');
            $app->forgetInstance(StartSession::class);
            $app->forgetInstance('cache');
            $app->forgetInstance('cache.store');
            $app->forgetInstance(CandidateStore::class);
            $app->instance(RestrictionJournal::class, $this->journal);
            $app->instance(BlockRegistry::class, $this->registry);
            $app->make(ReleaseStore::class)->register($this->registry);
        };

        $configureSharedStores($this->app);

        // Boot #1: Seed a real file-backed server session & POST /admin/publication/prepare with real snapshots over HTTP!
        $sessionCookieName = (string) $this->app['config']->get('session.cookie');
        $rawSessionId = str_repeat('a', 40);
        $this->app['session']->setId($rawSessionId);
        $this->app['session']->start();
        $this->app['session']->put(auth()->guard()->getName(), $this->publisherA->getAuthIdentifier());
        $this->app['session']->save();

        $prepResp = $this->withCredentials()->withCookie($sessionCookieName, $rawSessionId)->postJson('https://a.test/admin/publication/prepare', [
            'baseGeneration' => null,
            'revisions' => [
                'delivery' => ['ru' => $revs['delivery']],
                'promo' => ['ru' => $revs['promo']],
                'weekly' => ['ru' => $revs['weekly']],
                'main-menu' => ['ru' => $revs['menu']],
            ],
            'snapshots' => ['city' => $snap->toArray()],
            'theme' => 'agency',
            'release' => 'b1',
        ]);
        $prepResp->assertStatus(200);
        $prepData = $prepResp->json();
        self::assertNotEmpty($prepData['manifestRef']);
        self::assertNotEmpty($prepData['impactRef']);
        self::assertFileExists($sharedSessionDir.'/'.$rawSessionId);

        // Capture the REAL encrypted session cookie emitted by Boot #1!
        $encryptedSessionCookie = null;
        foreach ($prepResp->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $sessionCookieName) {
                $encryptedSessionCookie = $cookie->getValue();
                break;
            }
        }
        self::assertIsString($encryptedSessionCookie);
        self::assertNotSame('', $encryptedSessionCookie);

        // Boot #2: Destroy app #1 and create a BRAND NEW Laravel application instance (fresh in-memory container!)
        $app1ObjectId = spl_object_id($this->app);
        $this->refreshApplication();
        $app2ObjectId = spl_object_id($this->app);
        self::assertNotSame($app1ObjectId, $app2ObjectId, 'Second request must run in a brand new Laravel Application instance');
        $configureSharedStores($this->app);

        // Negative: Different server session in Boot #2 trying to publish Boot #1's candidate -> 409 candidate_session_mismatch!
        $wrongSessionId = str_repeat('b', 40);
        $this->app['session']->setId($wrongSessionId);
        $this->app['session']->start();
        $this->app['session']->put(auth()->guard()->getName(), $this->publisherA->getAuthIdentifier());
        $this->app['session']->save();

        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $wrongSessResp = $this->withCredentials()->withCookie($sessionCookieName, $wrongSessionId)->postJson('https://a.test/admin/publication/publish', [
            'operationKey' => 'http-2boot-wrong-sess',
            'baseGeneration' => null,
            'revisions' => [
                'delivery' => ['ru' => $revs['delivery']],
                'promo' => ['ru' => $revs['promo']],
                'weekly' => ['ru' => $revs['weekly']],
                'main-menu' => ['ru' => $revs['menu']],
            ],
            'impactRef' => $prepData['impactRef'],
            'manifestRef' => $prepData['manifestRef'],
        ]);
        $wrongSessResp->assertStatus(409);
        self::assertSame('candidate_session_mismatch', $wrongSessResp->json('code'));

        // Positive: Boot #3 (completely independent Laravel boot with ZERO in-memory session/auth/candidate state!)
        // presenting ONLY the encrypted session cookie emitted by Boot #1 loads BOTH auth session from file store
        // AND prepared candidate from shared file cache -> 200!
        $this->refreshApplication();
        $app3ObjectId = spl_object_id($this->app);
        self::assertNotSame($app1ObjectId, $app3ObjectId);
        self::assertNotSame($app2ObjectId, $app3ObjectId);
        $configureSharedStores($this->app);
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $pubResp = $this->withCredentials()->withUnencryptedCookie($sessionCookieName, $encryptedSessionCookie)->postJson('https://a.test/admin/publication/publish', [
            'operationKey' => 'http-2boot-ok',
            'baseGeneration' => null,
            'revisions' => [
                'delivery' => ['ru' => $revs['delivery']],
                'promo' => ['ru' => $revs['promo']],
                'weekly' => ['ru' => $revs['weekly']],
                'main-menu' => ['ru' => $revs['menu']],
            ],
            'impactRef' => $prepData['impactRef'],
            'manifestRef' => $prepData['manifestRef'],
        ]);
        $pubResp->assertStatus(200);
        self::assertSame('g1', $pubResp->json('generation'));
        self::assertSame('http-2boot-ok', $pubResp->json('operationKey'));

        // Verify published page via HTTP GET renders the 6 pickup points from the HTTP-passed snapshot!
        $httpGet = $this->get('https://a.test/promo');
        $httpGet->assertStatus(200);
        self::assertSame(6, substr_count((string) $httpGet->getContent(), 'pickup__row'));
    }

    /**
     * T11-R1-09:
     * Single effective-values resolver produces IDENTICAL values (2, 8, 4) in CompareImpact AND ReadPublishedPage:
     * - branch-a: local=5 with developer lock pin=2 -> 2
     * - child-block: uses section `child` inheriting `weekly.limit=8` -> 8 (and `weekly` impact includes this page!)
     * - theme-block: no local/shared value under theme `showcase` (defaults.limit=4) -> 4
     */
    public function test_r2_unified_effective_values_impact_and_public_read_parity(): void
    {
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        $weeklyV1 = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 6]));
        $childSec = $this->sealDocument('child', NodeKind::Section, new SectionBody(['preset' => 'weekly']));

        $matrixPage = $this->sealDocument(
            'values-matrix',
            NodeKind::Page,
            new PageBody(null, 'values-matrix', ['title' => 'Матрица значений', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement('branch-a', 'studio.pickup-points', 1, 'compact', 'weekly', ['collection' => 'city', 'limit' => 5]),
                    new Placement('child-block', 'studio.pickup-points', 1, 'compact', 'child', ['collection' => 'city']),
                    new Placement('theme-block', 'studio.pickup-points', 1, 'compact', null, ['collection' => 'city']),
                ]),
            ]),
            sharedSections: ['weekly' => ['limit' => 6], 'child' => ['limit' => 6]],
        );

        // Publish g1 with theme `showcase` (defaults limit=4) and locked pin branch-a=2.
        $g1Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'weekly' => ['ru' => $weeklyV1->revision],
                    'child' => ['ru' => $childSec->revision],
                    'values-matrix' => ['ru' => $matrixPage->revision],
                ],
                snapshots: ['city' => $snap->toArray()],
                theme: 'showcase',
                release: 'b1',
                lockedValuesByInstance: ['branch-a' => ['limit' => 2]],
            ),
            'sess-r2-09',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'r2-09-g1'),
        ));

        // Update weekly w2=8 -> verify CompareImpact reports:
        // - branch-a locked at 2 (unchanged)
        // - child-block changes 6 -> 8 AND is attributed to `weekly` ancestor section impact!
        // - theme-block stays 4 (showcase theme default)!
        $weeklyV2 = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g2Cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: ['weekly' => ['ru' => $weeklyV2->revision]],
                theme: 'showcase',
                release: 'b1',
                lockedValuesByInstance: ['branch-a' => ['limit' => 2]],
            ),
            'sess-r2-09',
        ));

        // Verify CompareImpact attributes BOTH branch-a AND child-block (via child->weekly inheritance!) to `weekly`!
        $weeklyImpact = $g2Cand->impact->sectionImpacts['weekly'];
        self::assertSame(1, $weeklyImpact['linkedPages']);
        self::assertSame(2, $weeklyImpact['linkedOccurrences']);
        self::assertSame(1, $weeklyImpact['changedPages']);
        self::assertSame(1, $weeklyImpact['changedOccurrences']);

        // Verify CompareImpact effective change on child-block is 6 -> 8!
        $childChange = null;
        foreach ($g2Cand->impact->affectedPages[0]['effectiveChanges'] as $ch) {
            if (($ch['instanceChain'] ?? null) === ['child-block']) {
                $childChange = $ch['fields']['limit'] ?? null;
            }
        }
        self::assertSame(['before' => 6, 'after' => 8, 'source' => 'shared'], $childChange);

        // Verify CompareImpact recorded locked exception for branch-a with effectiveValue=2!
        $lockedExc = array_values(array_filter(
            $g2Cand->impact->exceptions,
            static fn (array $e): bool => $e['reason'] === 'locked' && $e['instanceChain'] === ['branch-a'] && $e['field'] === 'limit',
        ));
        self::assertCount(1, $lockedExc);
        self::assertSame(2, $lockedExc[0]['effectiveValue']);

        // Publish g2 and read via ReadPublishedPage WITHOUT passing any manual overrides!
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g2Cand, 'r2-09-g2'),
        ));

        $read = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/values-matrix', 'a.test'));
        self::assertSame(200, $read['status']);
        // Exact parity with CompareImpact: 2 (locked pin), 8 (inherited child->weekly), 4 (showcase theme default)!
        self::assertSame(2, $read['blocks'][0]['data']['limit']);
        self::assertSame('locked', $read['blocks'][0]['data']['limitSource']);
        self::assertCount(2, $read['blocks'][0]['data']['items']);

        self::assertSame(8, $read['blocks'][1]['data']['limit']);
        self::assertSame('shared', $read['blocks'][1]['data']['limitSource']);
        self::assertCount(8, $read['blocks'][1]['data']['items']);

        self::assertSame(4, $read['blocks'][2]['data']['limit']);
        self::assertSame('theme', $read['blocks'][2]['data']['limitSource']);
        self::assertCount(4, $read['blocks'][2]['data']['items']);
    }

    public function test_r2_public_read_resolves_registered_block_fields_from_shared_section(): void
    {
        $shared = $this->sealDocument(
            'shared-heading',
            NodeKind::Section,
            new SectionBody(['heading' => 'Shared heading']),
        );
        $page = $this->sealDocument(
            'shared-heading-page',
            NodeKind::Page,
            new PageBody(
                null,
                'shared-heading-page',
                ['title' => 'Shared heading page', 'index' => true],
                ['main' => new Slot('main', [
                    new Placement('heading', 'core.heading', 1, 'default', 'shared-heading'),
                ])],
            ),
        );

        $candidate = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'shared-heading' => ['ru' => $shared->revision],
                    'shared-heading-page' => ['ru' => $page->revision],
                ],
                theme: 'agency',
                release: 'b1',
            ),
            'sess-shared-heading',
        ));
        $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($candidate, 'shared-heading-publish'),
        ));

        $read = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle(
            $this->siteA,
            Viewer::guest(),
            '/shared-heading-page',
            'a.test',
        ));

        self::assertSame(200, $read['status']);
        self::assertSame('Shared heading', $read['blocks'][0]['data']['heading']);
        self::assertStringContainsString('<h2>Shared heading</h2>', $read['html']);
    }

    /**
     * T11-R1-10, T11-R1-11, T11-R1-12, T11-R1-13, T11-R1-14:
     * - T11-R1-10: Spoofed RouteContribution::target with valid entityId -> 409 catalog_target_mismatch;
     *   catalog mutation between Prepare and Publish -> 409 catalog_changed before CAS!
     * - T11-R1-11: Sibling weekly-only publish preserves all 100 catalog routes, aliases, and /shop subtree reservation;
     *   reclaiming another page's previous route -> 409 previous_route_conflict!
     * - T11-R1-12: `ru` root page with slug `en` -> 422 ambiguous_locale_path; `/pages/delivery` -> 409 reserved_prefix_conflict!
     * - T11-R1-13: Real HTTP GET/HEAD /delivery -> assertStatus(200), full HTML5 doc with canonical, SEO, menu, CSS;
     *   permitted domain alias www.a.test -> 301 -> https://a.test/delivery!
     * - T11-R1-14: Route-only publish with revisions=[] replayed after CandidateStore loss returns exact revisions=[]!
     */
    public function test_r2_catalog_target_verification_route_preservation_collisions_locales_html_and_replay(): void
    {
        $catalogSlug = $this->profile === 'store' ? 'fixture-catalog' : 'shop';
        $catalogRoot = '/'.$catalogSlug;
        $revs = $this->seedBaselineRevisions();
        $snap = $this->seedPickupPointsAndPrepareSnapshot(12);

        // Register permitted domain alias www.a.test in sit_domains for siteA (T11-R1-13).
        DB::table('sit_domains')->insert([
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'host' => 'www.a.test',
        ]);

        // --- T11-R1-12 Negatives ---
        // 1. Russian (default locale) root page with slug 'en' -> 422 ambiguous_locale_path!
        $ruEnPage = $this->sealDocument('ru-en-clash', NodeKind::Page, new PageBody(null, 'en', ['title' => 'Bad EN', 'index' => true], ['main' => new Slot('main', [])]));
        $this->assertPrepareRejected('ambiguous_locale_path', 422, new ChangeSet(
            baseGeneration: null,
            revisions: ['ru-en-clash' => ['ru' => $ruEnPage->revision]],
        ));

        // 2. Page with parent 'pages' and child 'delivery' (/pages/delivery) collides with Laravel SiteRoutes -> 409 reserved_prefix_conflict!
        $pagesParent = $this->sealDocument('pages-root', NodeKind::Page, new PageBody(null, 'pages', ['title' => 'Pages', 'index' => true], ['main' => new Slot('main', [])]));
        $pagesChild = $this->sealDocument('pages-del', NodeKind::Page, new PageBody('pages-root', 'delivery', ['title' => 'Del', 'index' => true], ['main' => new Slot('main', [])]));
        $this->assertPrepareRejected('reserved_prefix_conflict', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['pages-root' => ['ru' => $pagesParent->revision], 'pages-del' => ['ru' => $pagesChild->revision]],
        ));

        // --- T11-R1-10 Negatives ---
        $catalogData = [];
        $g1CatalogEntries = [
            new RouteContribution('ru', $catalogRoot, 'store.catalog', 'catalog-root', 'canonical', true),
        ];
        for ($i = 0; $i < 100; $i++) {
            $slug = $i === 0 ? 'cup' : sprintf('item-%03d', $i);
            $uuid = sprintf('00000000-0000-7000-8000-000000002%03d', $i);
            $aliases = $i === 0 ? ['old-cup'] : [];
            $catalogData[$slug] = ['entityId' => $uuid, 'canonical' => $slug, 'aliases' => $aliases];
            $g1CatalogEntries[] = new RouteContribution('ru', $catalogRoot.'/'.$slug, 'store.catalog', $uuid, 'canonical', true, entityId: $uuid, entityType: 'product');
            if ($i === 0) {
                $g1CatalogEntries[] = new RouteContribution('ru', '/old-cup', 'store.catalog', $uuid, 'redirect', false, entityId: $uuid, entityType: 'product');
            }
        }
        $mutableAdapter = new MutableFixtureCatalogUrlRoutes($catalogData);
        $this->app->instance(CatalogRouteAdapter::class, $mutableAdapter);

        // T11-R1-10a: Keep valid entityId of `cup`, spoof ONLY RouteContribution::target -> 409 catalog_target_mismatch!
        $cupUuid = '00000000-0000-7000-8000-000000002000';
        $spoofedUuid = '00000000-0000-7000-8000-000000009999';
        $this->assertPrepareRejected('catalog_target_mismatch', 409, new ChangeSet(
            baseGeneration: null,
            revisions: ['delivery' => ['ru' => $revs['delivery']], 'weekly' => ['ru' => $revs['weekly']]],
            snapshots: ['city' => $snap->toArray()],
            routeContributions: [
                new RouteContribution('ru', $catalogRoot.'/cup', 'store.catalog', $spoofedUuid, 'canonical', true, entityId: $cupUuid, entityType: 'product'),
            ],
            reservedSubtrees: [$catalogRoot],
            catalogAdapter: $mutableAdapter,
        ));

        // Publish g1 with all 100 catalog products, /old-cup redirect, /shop subtree, and CMS pages + main-menu!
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
                routeContributions: $g1CatalogEntries,
                reservedSubtrees: [$catalogRoot],
                catalogAdapter: $mutableAdapter,
            ),
            'sess-r2-routes',
        ));
        $g1ReceiptR2 = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g1Cand, 'r2-routes-g1'),
        ));

        // T11-R1-10b: Prepare g2 with catalog routes, then mutate adapter BEFORE Publish -> 409 catalog_changed!
        $g2CatCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 1,
                revisions: [],
                routeContributions: $g1CatalogEntries,
                reservedSubtrees: [$catalogRoot],
                catalogAdapter: $mutableAdapter,
            ),
            'sess-r2-cat-race',
        ));
        $mutableAdapter->bySlug['cup']['canonical'] = 'cup-renamed';
        $beforeCatRace = $this->dbSnapshot();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                PublishInput::fromCandidate($g2CatCand, 'r2-cat-race'),
            ));
            self::fail('Expected 409 catalog_changed when catalog mutates between Prepare and Publish');
        } catch (PublicationException $e) {
            self::assertSame('catalog_changed', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }
        self::assertSame($beforeCatRace, $this->dbSnapshot());
        $mutableAdapter->bySlug['cup']['canonical'] = 'cup';

        // --- T11-R1-14: Route-only publish with revisions=[] + lost response replay returns exact revisions=[] ---
        $g2RouteOnlyInput = PublishInput::fromCandidate($g2CatCand, 'r2-route-only-g2');
        $g2RouteOnlyReceipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            $g2RouteOnlyInput,
        ));
        self::assertSame([], $g2RouteOnlyReceipt->revisions);
        self::assertFalse($g2RouteOnlyReceipt->replayed);

        app(CandidateStore::class)->clearAll();
        $g2Replay = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            $g2RouteOnlyInput,
        ));
        self::assertTrue($g2Replay->replayed);
        self::assertSame([], $g2Replay->revisions, 'T11-R1-14: Replay of revisions=[] publish must return exact [] revisions');
        self::assertSame($g2RouteOnlyReceipt->eventId, $g2Replay->eventId);
        self::assertCount(1, $this->readInFreshConnection('sys_outbox_messages', ['correlation_id' => 'r2-route-only-g2'])['rows']);

        // --- T11-R1-11: Sibling publish changing ONLY `weekly` (empty routeContributions & reservedSubtrees)
        // MUST preserve all 100 catalog routes, /old-cup redirect, AND /shop subtree reservation! ---
        $w2Key = $this->sealDocument('weekly', NodeKind::Section, new SectionBody(['limit' => 8]));
        $g3WeeklyOnlyCand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: 2,
                revisions: ['weekly' => ['ru' => $w2Key->revision]],
            ),
            'sess-r2-weekly-only',
        ));
        $g3Receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($g3WeeklyOnlyCand, 'r2-weekly-only-g3'),
        ));
        self::assertSame(3, $g3Receipt->generation);

        // Verify ALL 100 products + /shop + /old-cup survived g3 intact!
        $g3Routes = (new GenerationRows)->listRoutesForGeneration($this->siteA, 3);
        $catalogRoutesG3 = array_values(array_filter($g3Routes, static fn (array $r): bool => $r['owner'] === 'store.catalog'));
        self::assertCount(102, $catalogRoutesG3); // /shop + 100 products + /old-cup!
        $readCupG3 = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), $catalogRoot.'/cup', 'a.test'));
        self::assertSame(200, $readCupG3['status']);
        self::assertSame($cupUuid, $readCupG3['target']);
        $readOldCupG3 = $this->asGuestA(fn () => app(ReadPublishedPage::class)->handle($this->siteA, Viewer::guest(), '/old-cup', 'a.test'));
        self::assertSame([301, 'https://a.test'.$catalogRoot.'/cup'], [$readOldCupG3['status'], $readOldCupG3['location']]);

        // Verify /shop subtree reservation was ALSO preserved: CMS page under /shop/new-item is STILL rejected!
        $shopCmsRoot = $this->sealDocument('shop-cms-root', NodeKind::Page, new PageBody(null, $catalogSlug, ['title' => 'Shop', 'index' => true], ['main' => new Slot('main', [])]));
        $this->assertPrepareRejected('reserved_subtree_conflict', 409, new ChangeSet(
            baseGeneration: 3,
            revisions: ['shop-cms-root' => ['ru' => $shopCmsRoot->revision]],
        ));

        // T11-R1-11b: Collision when another page tries to take over a previous path of a moved page -> 409 previous_route_conflict!
        $deliveryMoved = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(null, 'delivery-v2', ['title' => 'Выдача v2', 'index' => true], ['main' => new Slot('main', [])]),
        );
        $hijacker = $this->sealDocument(
            'hijack-page',
            NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Hijack', 'index' => true], ['main' => new Slot('main', [])]),
        );
        $this->assertPrepareRejected('previous_route_conflict', 409, new ChangeSet(
            baseGeneration: 3,
            revisions: [
                'delivery' => ['ru' => $deliveryMoved->revision],
                'hijack-page' => ['ru' => $hijacker->revision],
            ],
        ));

        // --- T11-R1-13: Real HTTP GET /delivery, HEAD /delivery, full HTML5 SEO/canonical/menu, and permitted domain alias 301 ---
        $getDel = $this->get('https://a.test/delivery');
        $getDel->assertStatus(200);
        self::assertStringContainsString('no-store', (string) $getDel->headers->get('Cache-Control'));
        self::assertStringContainsString('text/html', (string) $getDel->headers->get('Content-Type'));
        $html = (string) $getDel->getContent();
        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringContainsString('<html lang="ru">', $html);
        self::assertStringContainsString('<title>Выдача</title>', $html);
        self::assertStringContainsString('<meta name="robots" content="index, follow">', $html);
        self::assertStringContainsString('<link rel="canonical" href="https://a.test/delivery">', $html);
        self::assertStringContainsString('<nav aria-label="Site navigation">', $html);
        self::assertStringContainsString('<a href="/delivery">Выдача</a>', $html);
        self::assertStringContainsString('/assets/b1/', $html);

        $headDel = $this->head('https://a.test/delivery');
        $headDel->assertStatus(200);
        self::assertSame('', (string) $headDel->getContent());
        self::assertStringContainsString('no-store', (string) $headDel->headers->get('Cache-Control'));

        // Permitted domain alias www.a.test -> single-hop 301 to canonical https://a.test/delivery!
        $aliasResp = $this->get('https://www.a.test/delivery');
        $aliasResp->assertStatus(301);
        self::assertSame('https://a.test/delivery', $aliasResp->headers->get('Location'));

        $httpDelSnap = $this->saveProtocolSnapshot('http-delivery-canonical', $html);
        $this->recordProtocol('r2_routes_html_and_alias', [
            'preservedCatalogRoutesG3' => count($catalogRoutesG3),
            'httpGetDeliveryStatus' => $getDel->getStatusCode(),
            'httpHeadDeliveryStatus' => $headDel->getStatusCode(),
            'httpAliasRedirectStatus' => $aliasResp->getStatusCode(),
            'httpAliasLocation' => $aliasResp->headers->get('Location'),
            'deliveryHtmlSha256' => $httpDelSnap['sha256'],
            'snapshot' => $httpDelSnap,
            'transitions' => [
                $this->extractImpactAudit($g1Cand, $g1ReceiptR2),
                $this->extractImpactAudit($g2CatCand, $g2RouteOnlyReceipt),
                $this->extractImpactAudit($g3WeeklyOnlyCand, $g3Receipt),
            ],
        ]);
    }

    /**
     * T11-V2-R1-01: Single source of truth for reserved system prefixes between CompileRoutes and PublicationRoutes HTTP fallback.
     * - Root slug `livewire` (ru) is NOT reserved by CompileRoutes::SYSTEM_PREFIXES or mounted routes -> compiles, publishes,
     *   and is served end-to-end by GET/HEAD /livewire (200) and GET/HEAD /livewire/info (200).
     * - Every reserved prefix in CompileRoutes::SYSTEM_PREFIXES (/admin, /api, /auth, /preview, /media, /assets, /pages, /public-page)
     *   is consistently rejected by CompileRoutes (409 reserved_prefix_conflict, DB unchanged) AND by HTTP boundary (404 / mounted owner).
     */
    public function test_v2_reserved_prefixes_consistency_between_compiler_and_http_including_livewire_slug(): void
    {
        $reserved = CompileRoutes::collectReservedPrefixes();
        self::assertNotContains('livewire', CompileRoutes::SYSTEM_PREFIXES);
        self::assertNotContains('livewire', $reserved);
        foreach (CompileRoutes::SYSTEM_PREFIXES as $prefix) {
            self::assertContains($prefix, $reserved);
        }

        // 1. Positive end-to-end PHP + HTTP: root page with slug `livewire` + child `livewire/info` (ru).
        $lwRoot = $this->sealDocument(
            'livewire-root',
            NodeKind::Page,
            new PageBody(
                parentId: null,
                slug: 'livewire',
                seo: ['title' => 'Страница Livewire', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'lw-intro',
                            type: 'core.text-media',
                            schemaVersion: 1,
                            variant: 'default',
                            overrides: ['heading' => 'Статья о Livewire', 'text' => 'Обычный опубликованный контент.'],
                        ),
                    ]),
                ],
            ),
        );
        $lwInfo = $this->sealDocument(
            'livewire-info',
            NodeKind::Page,
            new PageBody(
                parentId: 'livewire-root',
                slug: 'info',
                seo: ['title' => 'Подробности Livewire', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'lw-info-body',
                            type: 'core.text-media',
                            schemaVersion: 1,
                            variant: 'default',
                            overrides: ['heading' => 'Детали Livewire', 'text' => 'Дочерняя страница.'],
                        ),
                    ]),
                ],
            ),
        );

        $cand = $this->asPublisherA(fn () => app(PreparePublication::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            new ChangeSet(
                baseGeneration: null,
                revisions: [
                    'livewire-root' => ['ru' => $lwRoot->revision],
                    'livewire-info' => ['ru' => $lwInfo->revision],
                ],
            ),
            'sess-v2-livewire',
        ));
        $compiledPaths = array_map(static fn ($e): string => $e->normalizedPath, $cand->routeMap->entries);
        self::assertContains('/livewire', $compiledPaths);
        self::assertContains('/livewire/info', $compiledPaths);

        $receipt = $this->asPublisherA(fn () => app(Publish::class)->handle(
            $this->siteA,
            Viewer::authenticated($this->siteA),
            PublishInput::fromCandidate($cand, 'v2-livewire-slug-g1'),
        ));
        self::assertSame(1, $receipt->generation);

        // Real HTTP GET & HEAD /livewire -> 200 with full HTML5 canonical document!
        $getLw = $this->get('https://a.test/livewire');
        $getLw->assertStatus(200);
        self::assertStringContainsString('no-store', (string) $getLw->headers->get('Cache-Control'));
        self::assertStringContainsString('text/html', (string) $getLw->headers->get('Content-Type'));
        $lwHtml = (string) $getLw->getContent();
        self::assertStringContainsString('<!DOCTYPE html>', $lwHtml);
        self::assertStringContainsString('<html lang="ru">', $lwHtml);
        self::assertStringContainsString('<title>Страница Livewire</title>', $lwHtml);
        self::assertStringContainsString('<link rel="canonical" href="https://a.test/livewire">', $lwHtml);
        self::assertStringContainsString('Статья о Livewire', $lwHtml);

        $headLw = $this->head('https://a.test/livewire');
        $headLw->assertStatus(200);
        self::assertSame('', (string) $headLw->getContent());
        self::assertStringContainsString('no-store', (string) $headLw->headers->get('Cache-Control'));

        // Child route /livewire/info -> 200 for both GET and HEAD!
        $getLwInfo = $this->get('https://a.test/livewire/info');
        $getLwInfo->assertStatus(200);
        self::assertStringContainsString('<link rel="canonical" href="https://a.test/livewire/info">', (string) $getLwInfo->getContent());
        self::assertStringContainsString('Детали Livewire', (string) $getLwInfo->getContent());

        $headLwInfo = $this->head('https://a.test/livewire/info');
        $headLwInfo->assertStatus(200);
        self::assertSame('', (string) $headLwInfo->getContent());

        // 2. Negative consistency: reserved system prefixes are rejected by BOTH CompileRoutes (409) AND HTTP fallback (404)!
        $reservedSlugPrefixes = ['admin', 'api', 'auth', 'preview', 'media', 'assets', 'pages', 'public-page'];
        $compilerRejected = [];
        foreach ($reservedSlugPrefixes as $prefix) {
            $badRev = $this->sealDocument(
                'bad-prefix-'.$prefix,
                NodeKind::Page,
                new PageBody(null, $prefix, ['title' => 'Bad '.$prefix, 'index' => true], ['main' => new Slot('main', [])]),
            );
            $this->assertPrepareRejected('reserved_prefix_conflict', 409, new ChangeSet(
                baseGeneration: 1,
                revisions: ['bad-prefix-'.$prefix => ['ru' => $badRev->revision]],
            ));
            $compilerRejected[$prefix] = 409;
        }

        $httpProbes = [
            '/api/v1/offers?ids=v1' => 404,
            '/%61pi/v1/offers?ids=v1' => 404,
            '/admin/nonexistent' => 404,
            '/auth/nonexistent' => 404,
            '/preview/nonexistent/deep' => 404,
            '/media/nonexistent' => 404,
            '/assets/nonexistent' => 404,
            '/pages/nonexistent/deep' => 404,
        ];
        $httpObserved = [];
        foreach ($httpProbes as $uri => $expectedStatus) {
            $resp = $this->get('https://a.test'.$uri);
            $resp->assertStatus($expectedStatus);
            self::assertSame('', (string) $resp->getContent(), "Reserved URI {$uri} must return empty 404 body");
            self::assertStringContainsString('no-store', (string) $resp->headers->get('Cache-Control'));
            $httpObserved[$uri] = $resp->getStatusCode();
        }
        // Mounted /admin remains owned by Filament (403, not CMS fallback).
        $adminResp = $this->get('https://a.test/admin');
        $adminResp->assertStatus(403);
        $adminResp->assertExactJson(['error' => 'forbidden']);

        $this->recordProtocol('v2_reserved_prefixes_consistency', [
            'singleSourceSystemPrefixes' => CompileRoutes::SYSTEM_PREFIXES,
            'livewireReservedInCompiler' => in_array('livewire', $reserved, true),
            'getLivewireStatus' => $getLw->getStatusCode(),
            'headLivewireStatus' => $headLw->getStatusCode(),
            'getLivewireInfoStatus' => $getLwInfo->getStatusCode(),
            'headLivewireInfoStatus' => $headLwInfo->getStatusCode(),
            'compilerRejectedPrefixes' => $compilerRejected,
            'httpReservedFallbackProbes' => $httpObserved,
            'mountedAdminStatus' => $adminResp->getStatusCode(),
            'transitions' => [
                $this->extractImpactAudit($cand, $receipt),
            ],
        ]);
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

/**
 * Mutable catalog adapter fixture for testing catalog mutation between PreparePublication and Publish (T11-R1-10).
 */
final class MutableFixtureCatalogUrlRoutes implements CatalogRouteAdapter
{
    /** @param array<string, array{entityId: string, canonical: string, aliases: list<string>}> $bySlug */
    public function __construct(public array $bySlug) {}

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
        foreach ($this->bySlug as $row) {
            if ($row['canonical'] === $slug) {
                return [
                    'kind' => 'canonical',
                    'slug' => $row['canonical'],
                    'canonicalSlug' => $row['canonical'],
                    'entityId' => $row['entityId'],
                ];
            }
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
