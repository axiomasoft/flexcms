<?php

declare(strict_types=1);

namespace Tests\Feature;

use CoreX\Access\Roles\RoleAdministration;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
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
use FlexCMS\Content\Documents\StrictJsonDecoder;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\ImpactPreview;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Http\ContentRoutes;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\InspectorEvaluator;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewSelection;
use FlexCMS\Content\Preview\PreviewTicketStore;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\Schema\ContentSchemaManifest;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Feature\Content\ContentTestCase;

require_once __DIR__.'/Content/ContentTestCase.php';

/**
 * Target host verification suite for T09 (`vendor/bin/phpunit --filter EditTargetTest`).
 * Covers S, P, N, X, B, I, P3 12-template inspector corpus, HTTP auth/domain/site boundary order,
 * active Blade overrides, atomic PG17 transactions, corex_scope_tickets, and epoch close->drain->reopen.
 */
final class EditTargetTest extends ContentTestCase
{
    private const string CANARY = 'CANARY-T09-SECRET-9f8e7d6c';

    public function testSchemaPlanApplyCompareAndNegativeTamper(): void
    {
        // 1. Idempotent replay through REAL T02 PlanSchema + ApplySchema + CompareSchema matches pinned PG17 digest.
        $replay = $this->applyContentSchemaSet();
        self::assertSame(
            \FlexCMS\Delivery\Schema\SchemaDiff::STATE_APPLIED_CLEAN,
            $replay['report']->diff->state,
            'Idempotent Content schema replay must have zero drift',
        );
        self::assertSame(
            $this->contentManifest->buildExpectedCatalog($this->schemaMap, $this->profile, 1, 'pgsql', (string) getenv('DB_DATABASE'))->catalogDigest,
            $replay['snapshot']->catalogDigest,
        );

        // 2. Negative probe: tampered migration SHA-256 in schema-map fails at PlanSchema with migration_hash_mismatch!
        $before = $this->dbSnapshot();
        $tamperedPath = $this->workDir.'/tampered-schema-map.json';
        $tampered = json_decode((string) file_get_contents($this->repoRoot.'/packages/content/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        $tampered['releases']['v1']['migrations'][0]['sha256'] = str_repeat('0', 64);
        file_put_contents($tamperedPath, json_encode($tampered, JSON_THROW_ON_ERROR));

        try {
            $this->applyContentSchemaSet(ContentSchemaManifest::load($this->repoRoot, $tamperedPath));
            self::fail('Expected SchemaPlanException(migration_hash_mismatch)');
        } catch (SchemaPlanException $e) {
            self::assertSame('migration_hash_mismatch', $e->errorCode);
        }
        self::assertSame($before, $this->dbSnapshot());

        // 3. Negative probe: DisposableDatabaseGuard without marker rejects destructive reset without changing DB!
        foreach (['pgsql', 'control'] as $connName) {
            $db = DB::connection($connName);
            $unmarkedGuard = new DisposableDatabaseGuard('testing', '', [$db->getDatabaseName()]);
            try {
                $unmarkedGuard->resetPublicSchema($db, $db->getDatabaseName());
                self::fail('Expected UnsafeDatabaseResetException without disposable marker');
            } catch (UnsafeDatabaseResetException $e) {
                self::assertSame('disposable_guard_marker', $e->errorCode);
            }
        }
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testStrictJsonDecoderRejectsDuplicateKeysAndPreservesEmptyTypes(): void
    {
        $decoder = new StrictJsonDecoder();

        // Preserves {} as stdClass vs [] as empty array, plus null, false, 0.
        $parsed = $decoder->decode('{"emptyObj":{},"emptyList":[],"n":null,"f":false,"z":0}', objectsAsStdClass: true);
        self::assertInstanceOf(stdClass::class, $parsed);
        self::assertInstanceOf(stdClass::class, $parsed->emptyObj);
        self::assertSame([], $parsed->emptyList);
        self::assertNull($parsed->n);
        self::assertFalse($parsed->f);
        self::assertSame(0, $parsed->z);

        // Rejects duplicate keys at root or nested objects BEFORE PHP collapses them!
        foreach ([
            '{"limit":4,"limit":8}',
            '{"overrides":{"limit":4,"limit":8}}',
            '{"a":"ok"} trailing',
            "{\"a\":\"bad\0byte\"}",
            '[1,2,3]',
        ] as $idx => $bad) {
            try {
                $decoder->decodeObject($bad);
                self::fail("Expected ContentException for bad JSON #{$idx}");
            } catch (ContentException $e) {
                self::assertSame(422, $e->httpStatus);
                if ($idx <= 1) {
                    self::assertSame('duplicate_json_key', $e->errorCode);
                } else {
                    self::assertSame('invalid_json', $e->errorCode);
                }
            }
        }
    }

    /**
     * P3 · 12-template Inspector Corpus (`tests/Fixtures/Inspector/`):
     * Compares explicit server-bound addressing vs heuristic/automatic DOM matching on identical markup.
     * Enforces P3 kill-switch: heuristic makes >=1 wrong target and is automatically disabled,
     * while explicit server-bound addressing achieves 6 exact hits, 6 explicit refusals, 0 wrong targets!
     */
    public function testP3InspectorCorpusExplicitVsHeuristicWithKillSwitch(): void
    {
        $manualExpected = json_decode(
            (string) file_get_contents($this->repoRoot.'/tests/Fixtures/Inspector/expected.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $planExpected = json_decode(
            (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/cases/inspector.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        // Verify manual fixture expectations match plan/examples/blocks/fixtures/cases/inspector.json 1-to-1!
        self::assertCount(12, $manualExpected);
        self::assertCount(12, $planExpected);
        foreach ($planExpected as $i => $row) {
            self::assertSame($row['fixture'], $manualExpected[$i]['fixture']);
            self::assertSame($row['click'], $manualExpected[$i]['click']);
            self::assertSame($row['expected'], $manualExpected[$i]['expected']);
        }

        // Compile and render all 12 Blade templates with opaque preview tokens & separate public render check.
        $compiler = new BladeCompiler(new Filesystem(), $this->workDir.'/p3-views');
        $refs = [
            'intro-2.heading' => 'm_'.bin2hex(random_bytes(8)),
            'front-7.limit' => 'm_'.bin2hex(random_bytes(8)),
            'front-8.limit' => 'm_'.bin2hex(random_bytes(8)),
            'row.info1' => 'm_'.bin2hex(random_bytes(8)),
            'row.info2' => 'm_'.bin2hex(random_bytes(8)),
        ];
        $serverMap = [
            $refs['intro-2.heading'] => [
                'siteId' => 's1', 'nodeId' => 'delivery', 'revision' => 'r8',
                'instance' => 'intro-2', 'fieldId' => 'heading', 'layer' => 'local', 'definition' => 'core.text-media',
            ],
            $refs['front-7.limit'] => [
                'siteId' => 's1', 'nodeId' => 'delivery', 'revision' => 'r8',
                'instance' => 'front-7', 'fieldId' => 'limit', 'layer' => 'local', 'definition' => 'studio.pickup-points',
            ],
            $refs['front-8.limit'] => [
                'siteId' => 's1', 'nodeId' => 'delivery', 'revision' => 'r8',
                'instance' => 'front-8', 'fieldId' => 'limit', 'layer' => 'local', 'definition' => 'studio.pickup-points',
            ],
            $refs['row.info1'] => [
                'siteId' => 's1', 'nodeId' => 'delivery', 'revision' => 'r8',
                'instance' => 'front-7', 'fieldId' => 'limit', 'layer' => 'local', 'definition' => 'studio.pickup-points',
                'itemKey' => 'info1', 'requiresItemKey' => true,
            ],
            $refs['row.info2'] => [
                'siteId' => 's1', 'nodeId' => 'delivery', 'revision' => 'r8',
                'instance' => 'front-7', 'fieldId' => 'limit', 'layer' => 'local', 'definition' => 'studio.pickup-points',
                'itemKey' => 'info2', 'requiresItemKey' => true,
            ],
        ];

        $renderedFixtures = [];
        foreach ($manualExpected as $case) {
            $name = $case['fixture'];
            $tplFile = $this->repoRoot.'/tests/Fixtures/Inspector/'.$case['template'];
            self::assertFileExists($tplFile);

            $isPublicFixture = $name === 'public-cache';
            $vars = [
                'preview' => !$isPublicFixture,
                'refs' => $refs,
                'heading' => 'Как получить заказ',
                'text' => 'Вход со двора.',
                'label' => 'Пункты выдачи',
                'visible' => false,
                'items' => $name === 'loop-reordered'
                    ? [
                        ['id' => 'info2', 'title' => 'Второй пункт', 'address' => 'Другая ул., 2'],
                        ['id' => 'info1', 'title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1'],
                    ]
                    : [
                        ['id' => 'info1', 'title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1'],
                        ['id' => 'info2', 'title' => 'Второй пункт', 'address' => 'Другая ул., 2'],
                    ],
            ];

            $previewHtml = $this->renderBladeString($compiler, (string) file_get_contents($tplFile), $vars);
            $publicHtml = $this->renderBladeString($compiler, (string) file_get_contents($tplFile), ['preview' => false] + $vars);

            // Public HTML MUST contain ZERO preview markers, ZERO opaque tokens, and ZERO server paths!
            self::assertStringNotContainsString('data-flex-ref', $publicHtml, "Public leak in {$name}");
            self::assertStringNotContainsString('data-flex-item-key', $publicHtml, "Public itemKey leak in {$name}");
            foreach ($refs as $token) {
                self::assertStringNotContainsString($token, $publicHtml, "Opaque token leaked into public HTML for {$name}");
            }

            $renderedFixtures[$name] = [
                'html' => $previewHtml,
                'serverMap' => $isPublicFixture ? [] : $serverMap,
                'mode' => $isPublicFixture ? 'public' : 'preview',
            ];
        }

        $evaluator = new InspectorEvaluator();
        $report = $evaluator->compare($manualExpected, $renderedFixtures);

        // Explicit server-bound addressing: 6 exact hits, 6 explicit refusals, 0 wrong targets, NOT disabled!
        self::assertSame(6, $report['explicit']['exactHits']);
        self::assertSame(6, $report['explicit']['explicitRefusals']);
        self::assertSame(0, $report['explicit']['wrongTargets']);
        self::assertFalse($report['explicit']['disabled']);

        // Heuristic automatic addressing: makes wrong targets (loop-reordered, clone, dynamic-unknown, multiple-roots, etc.) -> DISABLED by P3 kill-switch!
        self::assertGreaterThan(0, $report['heuristic']['wrongTargets']);
        self::assertTrue($report['heuristic']['disabled'], 'P3 kill-switch MUST disable addressing strategy after >=1 wrong target');

        fwrite(
            STDOUT,
            sprintf(
                " [P3] explicit(hits=%d refusals=%d wrong=%d disabled=%d) heuristic(hits=%d refusals=%d wrong=%d disabled=%d)\n",
                $report['explicit']['exactHits'],
                $report['explicit']['explicitRefusals'],
                $report['explicit']['wrongTargets'],
                (int) $report['explicit']['disabled'],
                $report['heuristic']['exactHits'],
                $report['heuristic']['explicitRefusals'],
                $report['heuristic']['wrongTargets'],
                (int) $report['heuristic']['disabled'],
            ),
        );
    }

    /**
     * Preview ticket lifecycle, active Blade overrides (`projects/s1/compact`, `themes/agency/default`, package),
     * row.info1 -> front-7.limit + itemKey, reorder preserving ID, X (previous-revision marker substitution -> 409),
     * single-use HTML redemption, expiry, cross-session, cross-site, and origin checks.
     */
    public function testPreviewTicketLifecycleReorderSubstitutionAndAllActiveOverrides(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $now = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));
        $store = new PreviewTicketStore(static function () use (&$now): DateTimeImmutable {
            return $now;
        });
        $issuer = new IssuePreview($rows, $this->registry, $store, ttlSeconds: 60);
        $selector = new ResolveSelection($store, $rows, $this->registry);
        $snapshot = $this->makePickupSnapshotFixture($this->siteA);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($saver, $issuer, $selector, $snapshot, $docR8, &$now): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            // Seed d1 (variant=compact -> resolves projects/s1/blocks/studio.pickup-points/compact.blade.php!)
            $r1 = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'prev-seed-1', []), initialDocument: $docR8);
            self::assertSame(1, $r1->version);

            $ticket1 = $issuer->handle(
                scope: $this->siteA,
                viewer: $viewer,
                draftVersion: new DraftVersion('delivery', 'ru', 1, theme: 'agency', siteAlias: 's1'),
                sessionId: 'sess-editor-1',
                pickupSnapshot: $snapshot,
                allowedOrigin: 'https://a.test',
            );
            self::assertSame(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'], $ticket1->headers);
            self::assertStringContainsString('data-flex-preview-ref=', $ticket1->html);
            self::assertStringContainsString('data-flex-item-key="info1"', $ticket1->html);
            // Verify projects/s1 compact override was actually rendered (address before title)!
            self::assertMatchesRegularExpression('/<span>Тестовая площадь, 1<\/span>\s*<strong>Пункт на площади<\/strong>/', $ticket1->html);
            self::assertStringContainsString('projects/s1/blocks/studio.pickup-points/compact.blade.php', (string) $ticket1->selectedLayerTrace);

            // Also verify themes/agency default override renders cleanly when variant='default'!
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'prev-default-2', [
                ['op' => 'set_variant', 'instance' => 'front-7', 'variant' => 'default'],
            ]));
            $ticketAgency = $issuer->handle(
                scope: $this->siteA,
                viewer: $viewer,
                draftVersion: new DraftVersion('delivery', 'ru', 2, theme: 'agency', siteAlias: 's1'),
                sessionId: 'sess-editor-1',
                pickupSnapshot: $snapshot,
            );
            self::assertStringContainsString('pickup--agency', $ticketAgency->html);
            self::assertStringContainsString('themes/agency/blocks/studio.pickup-points/default.blade.php', (string) $ticketAgency->selectedLayerTrace);

            // Verify RenderMode::Public on the exact same presentation has ZERO preview markers or tickets!
            $pubRender = (new RenderPage())->handle(
                new SiteContext('s1'),
                new PagePresentation('delivery', 'agency', [
                    new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', (object) [
                        'label' => 'Пункты выдачи',
                        'emptyText' => 'Нет пунктов',
                        'items' => [(object) ['title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1']],
                    ]),
                ], $this->registry),
                RenderMode::Public,
            );
            self::assertStringNotContainsString('data-flex-preview-ref', $pubRender->html);
            self::assertStringNotContainsString($ticket1->token, $pubRender->html);

            // Single-use HTML preview redemption succeeds once and rejects second use (403 preview_ticket_used)!
            $redeemed = $issuer->redeemHtml($this->siteA, $viewer, $ticketAgency->token, 'sess-editor-1');
            self::assertSame(IssuePreview::SECURITY_HEADERS, $redeemed['headers']);
            try {
                $issuer->redeemHtml($this->siteA, $viewer, $ticketAgency->token, 'sess-editor-1');
                self::fail('Expected 403 preview_ticket_used on second HTML redemption');
            } catch (ContentException $e) {
                self::assertSame('preview_ticket_used', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }

            // Find the opaque marker for row.info1 in ticketAgency and resolve it via ResolveSelection!
            $itemMarker = null;
            foreach ($ticketAgency->opaqueMarkers as $tok) {
                $t = $selector->handle($this->siteA, $viewer, new PreviewSelection($ticketAgency->token, $tok, 'sess-editor-1'));
                if ($t->itemKey === 'info1') {
                    $itemMarker = $tok;
                    self::assertTrue($t->matched);
                    self::assertSame('front-7', $t->instance);
                    self::assertSame(['front-7'], $t->instanceChain);
                    self::assertSame('limit', $t->fieldId);
                    self::assertSame('studio.pickup-points', $t->definition);
                    self::assertSame('studio.pickup-points', $t->sourceLink);
                    self::assertTrue($t->editable);
                    break;
                }
            }
            self::assertNotNull($itemMarker, 'Opaque marker for row.info1 must resolve to front-7.limit');

            // Reorder [front-7, intro-2] -> saves d3 preserving IDs!
            $r3 = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 2, 'b1-studio-1', 'prev-reorder-3', [
                ['op' => 'reorder', 'slot' => 'main', 'order' => ['front-7', 'intro-2']],
            ]));
            self::assertSame(3, $r3->version);

            // Old ticket2 from d2 is now STALE (409 preview_stale)!
            $beforeNeg = $this->dbSnapshot();
            try {
                $selector->handle($this->siteA, $viewer, new PreviewSelection($ticketAgency->token, $itemMarker, 'sess-editor-1'));
                self::fail('Expected 409 preview_stale after draft reorder');
            } catch (ContentException $e) {
                self::assertSame('preview_stale', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }

            // Issue fresh preview ticket3 for d3 after reorder -> new ticket, exact selection of front-7 + itemKey=info1!
            $ticket3 = $issuer->handle(
                scope: $this->siteA,
                viewer: $viewer,
                draftVersion: new DraftVersion('delivery', 'ru', 3, theme: 'agency', siteAlias: 's1'),
                sessionId: 'sess-editor-1',
                pickupSnapshot: $snapshot,
                allowedOrigin: 'https://a.test',
            );
            self::assertNotSame($ticketAgency->token, $ticket3->token);

            // X (Control): Substitute marker from previous revision (ticketAgency) into current ticket3 -> 409 stale_selection!
            try {
                $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, $itemMarker, 'sess-editor-1', 'https://a.test'));
                self::fail('Expected 409 stale_selection when substituting marker from previous revision');
            } catch (ContentException $e) {
                self::assertSame('stale_selection', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }

            // Wrong postMessage origin -> 403 forbidden; wrong session -> 403 forbidden!
            $validMarker3 = $ticket3->opaqueMarkers[0];
            try {
                $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, $validMarker3, 'sess-editor-1', 'https://evil.test'));
                self::fail('Expected 403 on foreign origin');
            } catch (ContentException $e) {
                self::assertSame('forbidden', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }
            try {
                $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, $validMarker3, 'sess-other-user', 'https://a.test'));
                self::fail('Expected 403 on foreign session');
            } catch (ContentException $e) {
                self::assertSame('forbidden', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }

            // Unbound marker returns explicit unmatched target (no exception, no wrong block guess).
            $unmatched = $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, 'unbound:multiple-roots', 'sess-editor-1', 'https://a.test'));
            self::assertFalse($unmatched->matched);
            self::assertSame('multiple-roots', $unmatched->reason);
            self::assertNull($unmatched->fieldId);

            // Valid click on reordered d3 resolves to exact front-7 with itemKey=info1!
            $foundReordered = false;
            foreach ($ticket3->opaqueMarkers as $tok) {
                $t = $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, $tok, 'sess-editor-1', 'https://a.test'));
                if ($t->itemKey === 'info1') {
                    self::assertSame('front-7', $t->instance);
                    self::assertSame(3, $t->draftVersion);
                    $foundReordered = true;
                    break;
                }
            }
            self::assertTrue($foundReordered);

            // Advance clock past TTL -> 403 preview_expired!
            $now = $now->add(new DateInterval('PT120S'));
            try {
                $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, $validMarker3, 'sess-editor-1', 'https://a.test'));
                self::fail('Expected 403 preview_expired after TTL');
            } catch (ContentException $e) {
                self::assertSame('preview_expired', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }

            self::assertSame($beforeNeg, $this->dbSnapshot());
        });
    }

    /**
     * Verifies STRICT HTTP boundary order (`domain/site -> auth -> membership -> role` BEFORE payload validation!)
     * and resolved `site` logging in `content.denied` on all Content HTTP routes.
     */
    public function testHttpBoundaryOrderAuthDomainSiteBeforePayloadValidation(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $store = new PreviewTicketStore();
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);

        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $this->asStaffA(function () use ($saver, $docR8): void {
            $saver->handle($this->siteA, app(\FlexCMS\Sites\Viewer::class), new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'http-seed', []), initialDocument: $docR8);
        });

        /** @var Router $router */
        $router = app('router');
        (new ContentRoutes($saver, $issuer, $selector))->register($router);

        $logged = [];
        app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            if ($event->message === 'content.denied') {
                $logged[] = $event->context;
            }
        });

        $dispatch = function (string $method, string $url, string $rawJson, array $headers = []) use ($router): \Symfony\Component\HttpFoundation\Response {
            $req = Request::create($url, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $rawJson);
            foreach ($headers as $k => $v) {
                $req->headers->set($k, $v);
            }
            $prev = request();
            app()->instance('request', $req);
            try {
                $res = (clone $router)->dispatch($req);
                self::assertStringNotContainsString(self::CANARY, (string) $res->getContent());
                return $res;
            } finally {
                app()->instance('request', $prev);
            }
        };

        // Malformed payload with duplicate JSON keys + forbidden fields + canary (would be 422 IF payload were validated first!).
        $malformedPayload = '{"limit":4,"limit":8,"evil":"'.self::CANARY.'","expectedVersion":"bad"}';
        $before = $this->dbSnapshot();

        $endpoints = [
            ['PATCH', '/admin/content/drafts/delivery', 'draft.save'],
            ['POST', '/admin/content/preview/delivery', 'preview.issue'],
            ['POST', '/admin/content/preview/select', 'preview.select'],
            ['POST', '/admin/content/publish/delivery', 'content.publish'],
        ];

        // 1. Unknown domain & spoofed X-Forwarded-Host -> 404 hidden (site: null), NOT 422!
        foreach ($endpoints as [$method, $path, $op]) {
            auth()->guard()->forgetUser();
            $resUnknown = $dispatch($method, 'https://unknown.test'.$path, $malformedPayload);
            self::assertSame(404, $resUnknown->getStatusCode(), "Unknown host on {$path}");
            self::assertSame('application/problem+json', $resUnknown->headers->get('Content-Type'));
            self::assertTrue($resUnknown->headers->hasCacheControlDirective('private'));
            self::assertTrue($resUnknown->headers->hasCacheControlDirective('no-store'));
            self::assertSame('noindex, nofollow', $resUnknown->headers->get('X-Robots-Tag'));
            $body = json_decode((string) $resUnknown->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue(Str::isUuid($body['requestId']));
            self::assertSame(['operation' => $op, 'site' => null, 'reason' => 'hidden', 'requestId' => $body['requestId']], end($logged));

            $resFwd = $dispatch($method, 'https://a.test'.$path, $malformedPayload, ['X-Forwarded-Host' => 'b.test']);
            self::assertSame(404, $resFwd->getStatusCode(), "Spoofed X-Forwarded-Host on {$path}");
            self::assertNull(end($logged)['site']);
        }

        // 2. Unauthenticated guest on valid site a.test with malformed payload -> 401 authentication_required with RESOLVED site=SITE_A!
        auth()->guard()->forgetUser();
        foreach ($endpoints as [$method, $path, $op]) {
            $res = $dispatch($method, 'https://a.test'.$path, $malformedPayload);
            self::assertSame(401, $res->getStatusCode(), "Guest on {$path} must get 401 before payload validation");
            $body = json_decode((string) $res->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('authentication_required', $body['code']);
            self::assertSame(self::SITE_A, end($logged)['site'], 'content.denied MUST record resolved site after ResolveSite');
        }
        // Guest attempting GET /preview/{ticket} without auth -> 401 (never discloses preview map!)
        $resGuestPreview = $dispatch('GET', 'https://a.test/preview/nonexistent-ticket', '');
        self::assertSame(401, $resGuestPreview->getStatusCode());
        self::assertSame(self::SITE_A, end($logged)['site']);

        // 3. Foreign site member (editorA on b.test) with malformed payload -> 403 forbidden with RESOLVED site=SITE_B!
        auth()->guard()->setUser($this->editorA);
        foreach ($endpoints as [$method, $path, $op]) {
            $res = $dispatch($method, 'https://b.test'.$path, $malformedPayload);
            self::assertSame(403, $res->getStatusCode(), "Foreign site member on {$path} must get 403 before payload validation");
            self::assertSame(self::SITE_B, end($logged)['site']);
        }

        // 4. Editor attempting publish on a.test with malformed payload -> 403 forbidden BEFORE payload validation!
        $resPub = $dispatch('POST', 'https://a.test/admin/content/publish/delivery', $malformedPayload);
        self::assertSame(403, $resPub->getStatusCode());
        self::assertSame('forbidden', json_decode((string) $resPub->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(self::SITE_A, end($logged)['site']);

        // 5. Authorized editor on a.test with duplicate-key malformed JSON -> ONLY NOW reaches 422 duplicate_json_key!
        $resDup = $dispatch('PATCH', 'https://a.test/admin/content/drafts/delivery', $malformedPayload, ['Idempotency-Key' => 'http-dup-1']);
        self::assertSame(422, $resDup->getStatusCode());
        self::assertSame('duplicate_json_key', json_decode((string) $resDup->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(self::SITE_A, end($logged)['site']);

        // 6. Authorized editor valid HTTP flow: PATCH draft -> POST preview -> GET preview (single-use) -> POST select!
        $validReset = json_encode([
            'nodeId' => 'delivery',
            'instance' => 'front-7',
            'fieldId' => 'limit',
            'operation' => 'reset',
            'expectedVersion' => 'd1',
            'schemaRef' => 'pickup-points-v1',
        ], JSON_THROW_ON_ERROR);
        $resOk = $dispatch('PATCH', 'https://a.test/admin/content/drafts/delivery', $validReset, ['Idempotency-Key' => 'http-ok-1']);
        self::assertSame(200, $resOk->getStatusCode());
        self::assertSame(2, json_decode((string) $resOk->getContent(), true, flags: JSON_THROW_ON_ERROR)['version']);

        $resPrevIssue = $dispatch('POST', 'https://a.test/admin/content/preview/delivery', json_encode([
            'version' => 'd2',
            'locale' => 'ru',
            'theme' => 'agency',
            'siteAlias' => 's1',
        ], JSON_THROW_ON_ERROR), ['X-Preview-Session' => 'http-sess-1']);
        self::assertSame(200, $resPrevIssue->getStatusCode());
        $prevMeta = json_decode((string) $resPrevIssue->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $httpToken = (string) $prevMeta['token'];

        $resPrevHtml = $dispatch('GET', 'https://a.test/preview/'.$httpToken, '', ['X-Preview-Session' => 'http-sess-1']);
        self::assertSame(200, $resPrevHtml->getStatusCode());
        self::assertTrue($resPrevHtml->headers->hasCacheControlDirective('private'));
        self::assertTrue($resPrevHtml->headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex, nofollow', $resPrevHtml->headers->get('X-Robots-Tag'));
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prevErr = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="utf-8" ?>'.(string) $resPrevHtml->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErr);
        }
        $xpath = new \DOMXPath($dom);
        $refNodes = $xpath->query('//*[@data-flex-preview-ref]');
        self::assertNotFalse($refNodes);
        self::assertGreaterThanOrEqual(1, $refNodes->length);
        $firstEl = $refNodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $firstEl);
        $firstMarker = $firstEl->getAttribute('data-flex-preview-ref');
        self::assertStringStartsWith('m_', $firstMarker);

        // Second GET on same single-use preview ticket -> 403 preview_ticket_used!
        $resPrevReuse = $dispatch('GET', 'https://a.test/preview/'.$httpToken, '', ['X-Preview-Session' => 'http-sess-1']);
        self::assertSame(403, $resPrevReuse->getStatusCode());
        self::assertSame('preview_ticket_used', json_decode((string) $resPrevReuse->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(self::SITE_A, end($logged)['site']);

        // POST /admin/content/preview/select resolves verified FieldTarget!
        $resSel = $dispatch('POST', 'https://a.test/admin/content/preview/select', json_encode([
            'ticket' => $httpToken,
            'marker' => $firstMarker,
        ], JSON_THROW_ON_ERROR), ['X-Preview-Session' => 'http-sess-1']);
        self::assertSame(200, $resSel->getStatusCode());
        $selBody = json_decode((string) $resSel->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($selBody['matched']);
        self::assertSame('intro-2', $selBody['instance']);

        // 7. Revoke editor role in DB (committed & verified on fresh connection) -> malformed HTTP payload gets 403 with resolved SITE_A, NOT 422!
        DB::transaction(function (): void {
            app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA);
        });
        DB::purge('pgsql');
        $resAfterRevoke = $dispatch('PATCH', 'https://a.test/admin/content/drafts/delivery', $malformedPayload, ['Idempotency-Key' => 'http-revoked-1']);
        self::assertSame(403, $resAfterRevoke->getStatusCode());
        self::assertSame('forbidden', json_decode((string) $resAfterRevoke->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(self::SITE_A, end($logged)['site']);

        // Verify all negative probes did not leak tickets
        $this->assertCleanScopeTickets();
        self::assertNotSame($before, $this->dbSnapshot());
    }

    /**
     * Atomic SealRevision + cms_references (file, section, collection, node), rollback fault-injection,
     * SaveDraft isolation from published r8 references, damaged index detection & repair,
     * and 4/6 -> 4/8 -> 8/8 ImpactPreview + incomingReferences (jsonb_to_recordset) + T07 RecordSnapshot.
     */
    public function testAtomicRevisionReferencesRollbackAndIncomingImpact464888(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $collector = new CollectReferences();
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $sealer = new SealRevision($rows, $validator, $collector);
        $snapshot = $this->makePickupSnapshotFixture($this->siteA);

        $docR7 = $this->loadFixtureDocument($this->siteA, 'delivery-r7.json', NodeKind::Page, draftVersion: 0);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $docPromo = $this->loadFixtureDocument($this->siteA, 'promo-r2.json', NodeKind::Page, draftVersion: 0);
        $docWeekly1 = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, 'weekly', 'ru'), 0, null, new SectionBody(['limit' => 6]));
        $docMenu = new DraftDocument(1, 1, NodeKind::Menu, new DocumentKey($this->siteA, 'main-menu', 'ru'), 0, null, new MenuBody([
            new InternalLink('Выдача', 'delivery'),
        ]));

        $this->asStaffA(function () use ($saver, $sealer, $rows, $validator, $collector, $mapper, $snapshot, $docR7, $docR8, $docPromo, $docWeekly1, $docMenu): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            // 1. Seed & seal delivery r1 (from r7) then update draft to r8 & seal r2 (representing r8).
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'ir-d1', []), initialDocument: $docR7);
            $revR7Key = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 1));
            self::assertSame(1, $revR7Key->revision);

            // Update delivery to r8 content (adds image f7 + compact variant)
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'ir-d2', [
                ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Как получить заказ'],
                ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'text', 'value' => 'Вход со двора.'],
                ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'image', 'value' => ['fileRef' => 'f7', 'alt' => 'Вывеска над входом', 'decorative' => false]],
                ['op' => 'set_variant', 'instance' => 'front-7', 'variant' => 'compact'],
            ]));

            // Negative atomic rollback probe: throw fault inside SealRevision before references commit -> ZERO orphan revision!
            $beforeFault = $this->dbSnapshot();
            try {
                $sealer->handle(
                    $this->siteA,
                    $viewer,
                    new SealRequest('delivery', 'ru', expectedDraftVersion: 2),
                    beforeReferencesHook: static function (): void {
                        throw new RuntimeException('injected_reference_write_failure');
                    },
                );
                self::fail('Expected RuntimeException from injected fault');
            } catch (RuntimeException $e) {
                self::assertSame('injected_reference_write_failure', $e->getMessage());
            }
            self::assertSame($beforeFault, $this->dbSnapshot(), 'Failed reference write MUST roll back cms_revisions atomically');
            self::assertSame(1, count($this->readRowsInFreshConnection('cms_revisions', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
            ])));

            // Seal delivery r2 (= r8) atomically with file + section + collection references!
            $revR8Key = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 2));
            self::assertSame(2, $revR8Key->revision);

            // Seed & seal promo, weekly, and main-menu
            $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 0, 'b1-studio-1', 'ir-p1', []), initialDocument: $docPromo);
            $revPromoKey = $sealer->handle($this->siteA, $viewer, new SealRequest('promo', 'ru', expectedDraftVersion: 1));

            $saver->handle($this->siteA, $viewer, new DraftPatch('weekly', 'ru', 0, 'b1-studio-1', 'ir-w1', []), initialDocument: $docWeekly1);
            $revWeekly1Key = $sealer->handle($this->siteA, $viewer, new SealRequest('weekly', 'ru', expectedDraftVersion: 1));

            $saver->handle($this->siteA, $viewer, new DraftPatch('main-menu', 'ru', 0, 'b1-studio-1', 'ir-m1', []), initialDocument: $docMenu);
            $revMenuKey = $sealer->handle($this->siteA, $viewer, new SealRequest('main-menu', 'ru', expectedDraftVersion: 1));

            // Verify DISTINCT reference kinds persisted in PostgreSQL (observed via fresh PG connection)!
            $delRefs = $rows->readReferences($this->siteA, $revR8Key);
            $delKinds = array_map(static fn ($e): string => $e->kind.':'.$e->target, $delRefs->entries);
            self::assertSame(['file:f7', 'section:weekly', 'collection:studio.pickup-points/city'], $delKinds);

            $menuRefs = $rows->readReferences($this->siteA, $revMenuKey, NodeKind::Menu);
            self::assertSame(['node:delivery'], array_map(static fn ($e): string => $e->kind.':'.$e->target, $menuRefs->entries));

            // SaveDraft on delivery MUST NOT mutate cms_references of sealed r8!
            $r8RefsBeforeDraft = $rows->readReferences($this->siteA, $revR8Key)->toArray();
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 2, 'b1-studio-1', 'ir-d3-reset', [
                ['op' => 'reset_field', 'instance' => 'front-7', 'fieldId' => 'limit'],
            ]));
            self::assertSame($r8RefsBeforeDraft, $rows->readReferences($this->siteA, $revR8Key)->toArray());

            // Verify damaged derived cms_references is detected by multiset diff and repaired without changing cms_revisions!
            $revRowBefore = $this->readRowsInFreshConnection('cms_revisions', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
                'revision' => $revR8Key->revision,
            ])[0];
            DB::table('cms_references')
                ->where('installation_id', $this->siteA->installationId)
                ->where('site_id', $this->siteA->siteId)
                ->where('node_id', 'delivery')
                ->where('revision', $revR8Key->revision)
                ->where('kind', 'file')
                ->delete();

            $storedDamaged = $rows->readReferences($this->siteA, $revR8Key);
            $recomputed = $collector->handle(
                $this->siteA,
                $validator->handle($this->siteA, $viewer, $rows->read($this->siteA, $revR8Key)->toDraftDocument(0)),
                $revR8Key,
            );
            $diff = $recomputed->diffMultiset($storedDamaged);
            self::assertFalse($diff['equal'], 'Damaged cms_references index MUST be detected');
            self::assertCount(1, $diff['missingInOther']);

            $rows->rebuildReferences($this->siteA, $revR8Key, $recomputed);
            self::assertTrue($recomputed->equalsMultiset($rows->readReferences($this->siteA, $revR8Key)));
            $revRowAfter = $this->readRowsInFreshConnection('cms_revisions', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
                'revision' => $revR8Key->revision,
            ])[0];
            self::assertSame($revRowBefore, $revRowAfter, 'Rebuilding derived references must never alter immutable cms_revisions');

            // Verify incomingReferences (exact jsonb_to_recordset query) selects ONLY active map revisions (never leaks r7)!
            $incoming = $rows->incomingReferences($this->siteA, 'section', 'weekly', [
                ['node_id' => 'delivery', 'locale' => 'ru', 'revision' => $revR8Key->revision],
                ['node_id' => 'promo', 'locale' => 'ru', 'revision' => $revPromoKey->revision],
            ]);
            self::assertCount(2, $incoming);
            self::assertSame(['delivery', 'promo'], array_column($incoming, 'node_id'));
            self::assertSame([$revR8Key->revision, $revPromoKey->revision], array_column($incoming, 'revision'));

            // Verify 4/6 -> 4/8 -> 8/8 ImpactPreview progression & T07 RecordSnapshot visibility in FormState!
            $impact = new ImpactPreview();
            $acceptsLimit = static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12;

            $deliveryR8Doc = $rows->read($this->siteA, $revR8Key)->toDraftDocument(2);
            $promoR2Doc = $rows->read($this->siteA, $revPromoKey)->toDraftDocument(1);
            $deliveryR9Doc = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($deliveryR9Doc);

            // Step 1 (g41: w1=6): delivery=4 (local), promo=6 (shared) -> 4/6
            $g41 = $impact->compareSharedSection('weekly', 'limit', [$deliveryR8Doc, $promoR2Doc], ['limit' => 6], ['limit' => 6], $acceptsLimit, themeDefaults: ['limit' => 3]);
            self::assertSame(['delivery' => 4, 'promo' => 6], $g41['effectiveByPage']);

            // Step 2 (w1=6 -> w2=8): connected=[/delivery, /promo], changed=[/promo], exception=delivery(4 local) -> 4/8
            $g42 = $impact->compareSharedSection('weekly', 'limit', [$deliveryR8Doc, $promoR2Doc], ['limit' => 6], ['limit' => 8], $acceptsLimit, themeDefaults: ['limit' => 3]);
            self::assertSame(['/delivery', '/promo'], $g42['connectedPages']);
            self::assertSame(['/promo'], $g42['changedPages']);
            self::assertCount(1, $g42['exceptions']);
            self::assertSame('delivery', $g42['exceptions'][0]['nodeId']);
            self::assertSame(4, $g42['exceptions'][0]['effectiveValue']);
            self::assertSame(8, $g42['exceptions'][0]['valueAfterReset']);
            self::assertSame(['delivery' => 4, 'promo' => 8], $g42['effectiveByPage']);

            // Step 3 (after front-7.limit reset -> r9): delivery=8 (from weekly), promo=8 -> 8/8
            $g43 = $impact->compareSharedSection('weekly', 'limit', [$deliveryR9Doc, $promoR2Doc], ['limit' => 8], ['limit' => 8], $acceptsLimit, themeDefaults: ['limit' => 3]);
            self::assertSame(['delivery' => 8, 'promo' => 8], $g43['effectiveByPage']);
            self::assertSame([], $g43['exceptions']);

            // T07 RecordSnapshot is attached read-only in FormState (no address edit field exposed in CMS Content!).
            $formWithSnap = $mapper->toForm(
                scope: $this->siteA,
                viewer: $viewer,
                document: $deliveryR8Doc,
                sharedSectionsOverride: ['weekly' => ['revision' => 'w1', 'values' => ['limit' => 6]]],
                previewSharedOverride: ['weekly' => ['revision' => 'w2', 'values' => ['limit' => 8]]],
                pickupSnapshot: $snapshot,
            );
            self::assertSame('r7', $formWithSnap->pickupSnapshots['front-7']['revision']);
            self::assertSame($snapshot->sourceDigest, $formWithSnap->pickupSnapshots['front-7']['sourceDigest']);
            self::assertSame(['info1', 'info2'], $formWithSnap->pickupSnapshots['front-7']['itemKeys']);
            // N07 origin ladder shows 4 (local), 6 (active w1), 8 (preview w2), 3 (theme)
            $limitOrigin = $formWithSnap->slots['main'][1]['fields']['limit']['origin'];
            self::assertSame(4, $limitOrigin['value']);
            self::assertSame(6, $limitOrigin['afterReset']['value']);
            self::assertSame(8, $limitOrigin['afterResetPreview']['value']);
            self::assertArrayNotHasKey('address', $formWithSnap->slots['main'][1]['fields'], 'Pickup point address is owned by Studio Pickup, not editable in Content');
        });
    }

    /**
     * B (Return):
     * 1. Discard unconfirmed draft (proves dirty != before AND after == before on fresh PG connection!).
     * 2. Restore a new revision copy (r3 from r1, source='restore:r1') preserving historical r1/r2 immutably.
     * 3. Keyboard & narrow-screen accessibility protocol on EditPage + rendered edit-page.blade.php (0 storefront JS).
     */
    public function testRollbackDiscardDraftRestoreRevisionAndKeyboardProtocol(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper(
            $this->registry,
            sharedSections: ['weekly' => ['revision' => 'w2', 'values' => ['limit' => 8]]],
            themeDefaultsByBlock: ['studio.pickup-points' => ['limit' => 3]],
        );
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $sealer = new SealRevision($rows, $validator);
        $store = new PreviewTicketStore();
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($saver, $sealer, $rows, $mapper, $issuer, $selector, $docR8): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            // 1. Discard unconfirmed draft: before (no draft) -> dirty (draft saved) -> discard -> after == before!
            $beforeDiscard = $this->dbSnapshot();
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'b-draft-1', []), initialDocument: $docR8);
            $dirtyState = $this->dbSnapshot();
            self::assertNotSame($beforeDiscard, $dirtyState, 'Draft state MUST differ from before (anti self-confirming check)');

            self::assertTrue($rows->discardDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru')));
            $afterDiscard = $this->dbSnapshot();
            self::assertSame($beforeDiscard, $afterDiscard, 'Discarding unconfirmed draft must restore exact before state');
            self::assertSame([], $this->readRowsInFreshConnection('cms_drafts', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
            ]));

            // 2. Restore a new copy from previous revision: seal r1 (limit=4), reset & seal r2 (inherited), restore r3 from r1 (limit=4)!
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'b-rev-1', []), initialDocument: $docR8);
            $rev1 = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 1));
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'b-rev-2', [
                ['op' => 'reset_field', 'instance' => 'front-7', 'fieldId' => 'limit'],
            ]));
            $rev2 = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 2));
            $rev3 = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', restoreFromRevision: $rev1->revision));

            self::assertSame([1, 2, 3], [$rev1->revision, $rev2->revision, $rev3->revision]);
            $r1Loaded = $rows->read($this->siteA, $rev1);
            $r2Loaded = $rows->read($this->siteA, $rev2);
            $r3Loaded = $rows->read($this->siteA, $rev3);
            self::assertSame('restore:r1', $r3Loaded->source);
            self::assertSame(4, $r1Loaded->body->slots['main']->placements[1]->overrides['limit']);
            self::assertArrayNotHasKey('limit', $r2Loaded->body->slots['main']->placements[1]->overrides);
            self::assertSame(4, $r3Loaded->body->slots['main']->placements[1]->overrides['limit']);

            // 3. Keyboard & narrow-screen focus protocol on EditPage
            $panel = new EditPage($rows, $mapper, $saver, $issuer, $selector);
            $panel->configureContext(
                sessionId: 'kbd-session',
                theme: 'agency',
                siteAlias: 's1',
                sharedSections: ['weekly' => ['revision' => 'w2', 'values' => ['limit' => 8]]],
                themeDefaultsByBlock: ['studio.pickup-points' => ['limit' => 3]],
            );
            $panel->mount('delivery', 'ru');
            self::assertSame('block:intro-2', $panel->focusControl);

            // Tab to Move Down on intro-2 -> focus stays on intro-2, announcement logged, IDs preserved!
            $panel->moveBlock('main', 'intro-2', +1);
            self::assertSame(['front-7', 'intro-2'], array_column($panel->form->slots['main'], 'instance'));
            self::assertSame('block:intro-2', $panel->focusControl);
            self::assertNotEmpty($panel->announcements);

            // Move back Up -> focus remains on intro-2
            $panel->moveBlock('main', 'intro-2', -1);
            self::assertSame(['intro-2', 'front-7'], array_column($panel->form->slots['main'], 'instance'));
            self::assertSame('block:intro-2', $panel->focusControl);

            // Narrow screen (360px): select field -> toggle to preview -> return to form -> focus restored!
            $panel->setLocalField('front-7', 'limit', 4, 'local');
            self::assertSame('field:front-7:limit', $panel->focusControl);
            $panel->switchPane('preview');
            self::assertSame('preview', $panel->activePane);
            $panel->switchPane('form');
            self::assertSame('form', $panel->activePane);
            self::assertSame('field:front-7:limit', $panel->focusControl);

            // Render Filament Blade view: accessible controls + badges + ZERO storefront JS!
            $html = $panel->renderView();
            self::assertStringContainsString('tabindex="0"', $html);
            self::assertStringContainsString('aria-label="Выше"', $html);
            self::assertStringContainsString('aria-label="Ниже"', $html);
            self::assertStringContainsString('data-focus="field:front-7:limit"', $html);
            self::assertStringNotContainsString('<script', $html);

            // Delete first block -> focus moves to neighbor front-7; delete last -> focus moves to add-block!
            $panel->removeBlock('main', 'intro-2');
            self::assertSame('block:front-7', $panel->focusControl);
            $panel->removeBlock('main', 'front-7');
            self::assertSame('add-block', $panel->focusControl);

            // Discard unsaved restores clean server form!
            $panel->discardUnsaved();
            self::assertSame('loaded', $panel->status);
            self::assertFalse($panel->hasUnsavedChanges);
            self::assertCount(2, $panel->form->slots['main']);
        });
    }

    public function testScopeTicketsCleanAndEpochCloseDrainReopen(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $store = new PreviewTicketStore();
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $oldTicket = '';
        $oldMarker = '';
        $oldScope = $this->siteA;

        $this->asStaffA(function () use ($saver, $issuer, $docR8, &$oldTicket, &$oldMarker): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'epoch-1', []), initialDocument: $docR8);
            $t = $issuer->handle($this->siteA, $viewer, new DraftVersion('delivery', 'ru', 1, 'agency', 's1'), 'epoch-sess');
            $oldTicket = $t->token;
            $oldMarker = $t->opaqueMarkers[0];
        });

        // Full dual-cluster PG17 close -> drain -> reopen with stale-fence negative probe & distinct PIDs!
        $this->assertEpochCloseDrainReopen();

        // After epoch change: old preview ticket from e1 MUST be rejected (409 preview_stale)!
        $before = $this->dbSnapshot();
        $this->asStaffA(function () use ($selector, $oldTicket, $oldMarker, $oldScope): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);
            self::assertNotSame($oldScope->physical->restoreEpoch, $this->siteA->physical->restoreEpoch);
            try {
                $selector->handle($this->siteA, $viewer, new PreviewSelection($oldTicket, $oldMarker, 'epoch-sess'));
                self::fail('Expected 409 preview_stale after restoreEpoch change');
            } catch (ContentException $e) {
                self::assertSame('preview_stale', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
        });
        self::assertSame($before, $this->dbSnapshot());
        $this->assertCleanScopeTickets();
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int}> */
    public static function negativeDocumentBoundaryCases(): iterable
    {
        yield 'duplicate instance (rejections.json #1)' => ['duplicate_instance', 'duplicate_instance', 422];
        yield 'limit=0 out of range (rejections.json #2)' => ['limit_zero', 'field_out_of_range', 422];
        yield 'limit="8" string coercion rejected (rejections.json #3)' => ['limit_string', 'field_out_of_range', 422];
        yield 'unknown variant ghost (rejections.json #4)' => ['unknown_variant', 'unknown_variant', 422];
        yield 'unknown block type' => ['unknown_block', 'unknown_block', 422];
        yield 'unknown field injected' => ['unknown_field', 'unknown_field', 422];
        yield 'forbidden slot' => ['forbidden_slot', 'forbidden_slot', 422];
        yield 'more than 32 placements' => ['too_many_placements', 'too_many_placements', 422];
        yield 'nesting depth > 2' => ['max_depth_exceeded', 'max_depth_exceeded', 422];
        yield 'section cycle A->B->A' => ['section_cycle', 'section_cycle', 422];
        yield 'cross-site siteId spoof in JSON' => ['site_mismatch', 'site_mismatch', 404];
        yield 'script tag code injection in heading' => ['code_injection', 'field_out_of_range', 422];
        yield 'path traversal in image fileRef' => ['path_traversal_image', 'invalid_image_ref', 422];
        yield 'javascript href in menu link' => ['js_href_menu', 'invalid_link_href', 422];
    }

    #[DataProvider('negativeDocumentBoundaryCases')]
    public function testNegativeDocumentBoundaryInjections(string $case, string $expectedCode, int $expectedStatus): void
    {
        $this->seedStandardNodes($this->siteA);
        $before = $this->dbSnapshot();

        $extraSchemas = [
            'core.box' => [
                'key' => 'core.box',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['main', 'inner'],
                'childSlots' => ['inner'],
                'allowedVariants' => ['default'],
                'fields' => ['title' => ['type' => 'text', 'max' => 120, 'required' => false]],
            ],
        ];
        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);
        $r8Raw = json_decode(
            (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/documents/delivery-r8.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->asStaffA(function () use ($case, $expectedCode, $expectedStatus, $validator, $r8Raw): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            try {
                switch ($case) {
                    case 'duplicate_instance':
                        $r8Raw['slots']['main'][1]['instance'] = 'intro-2';
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'limit_zero':
                        $r8Raw['slots']['main'][1]['overrides']['limit'] = 0;
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'limit_string':
                        $r8Raw['slots']['main'][1]['overrides']['limit'] = '8';
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'unknown_variant':
                        $r8Raw['slots']['main'][1]['variant'] = 'ghost';
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'unknown_block':
                        $r8Raw['slots']['main'][1]['type'] = 'evil.shell';
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'unknown_field':
                        $r8Raw['slots']['main'][0]['overrides']['phpCode'] = 'system("id")';
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'forbidden_slot':
                        $slotCopy = $r8Raw['slots']['main'][0];
                        $slotCopy['instance'] = 'hdr-1';
                        $r8Raw['slots']['header'] = [$slotCopy];
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'too_many_placements':
                        $many = [];
                        for ($i = 1; $i <= 33; $i++) {
                            $many[] = new Placement("p-{$i}", 'core.text-media', 1, 'default', null, ['heading' => "H{$i}", 'text' => "T{$i}"]);
                        }
                        $doc = new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, 'delivery', 'ru'), 1, null, new PageBody(null, 'delivery', [], ['main' => new Slot('main', $many)]));
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'max_depth_exceeded':
                        $lvl3 = new Placement('b3', 'core.box', 1, 'default', null, ['title' => 'L3']);
                        $lvl2 = new Placement('b2', 'core.box', 1, 'default', null, ['title' => 'L2'], ['inner' => new Slot('inner', [$lvl3])]);
                        $lvl1 = new Placement('b1', 'core.box', 1, 'default', null, ['title' => 'L1'], ['inner' => new Slot('inner', [$lvl2])]);
                        $doc = new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, 'delivery', 'ru'), 1, null, new PageBody(null, 'delivery', [], ['main' => new Slot('main', [$lvl1])]));
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'section_cycle':
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc, sharedSectionsOverride: [
                            'weekly' => ['values' => ['preset' => 'sec-b']],
                            'sec-b' => ['values' => ['preset' => 'weekly']],
                        ]);
                        break;

                    case 'site_mismatch':
                        $r8Raw['siteId'] = self::SITE_B;
                        DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        break;

                    case 'code_injection':
                        $r8Raw['slots']['main'][0]['overrides']['heading'] = '<script>alert(1)</script>';
                        $doc = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $r8Raw, 1, null, 's1');
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'path_traversal_image':
                        new \FlexCMS\Content\Documents\ImageUse('../../etc/passwd', 'alt', false);
                        break;

                    case 'js_href_menu':
                        new InternalLink('Click', null, 'javascript:alert(1)');
                        break;
                }
                self::fail("Expected ContentException({$expectedCode}) for case {$case}");
            } catch (ContentException $e) {
                self::assertSame($expectedCode, $e->errorCode, $case);
                self::assertSame($expectedStatus, $e->httpStatus, $case);
            }
        });

        self::assertSame($before, $this->dbSnapshot());
    }

    /** @param array<string, mixed> $vars */
    private function renderBladeString(BladeCompiler $compiler, string $blade, array $vars): string
    {
        $php = $compiler->compileString($blade);
        $tmp = $this->workDir.'/tpl-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($tmp, $php);
        $render = static function (string $__file, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };

        return trim($render($tmp, $vars + ['__env' => app('view')]));
    }
}
