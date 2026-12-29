<?php

declare(strict_types=1);

namespace Tests\Feature;

use CoreX\Access\Roles\RoleAdministration;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Dom\HTMLDocument;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\ImageUse;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\ReferenceEntry;
use FlexCMS\Content\Documents\ReferenceSet;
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
use FlexCMS\Delivery\Schema\SchemaDiff;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use FlexCMS\Sites\Viewer;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Studio\Pickup\Queries\RecordSnapshot;
use Symfony\Component\HttpFoundation\Response;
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

    public function test_schema_plan_apply_compare_and_negative_tamper(): void
    {
        // 1. Idempotent replay through REAL T02 PlanSchema + ApplySchema + CompareSchema matches pinned PG17 digest.
        $replay = $this->applyContentSchemaSet();
        self::assertSame(
            SchemaDiff::STATE_APPLIED_CLEAN,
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

    public function test_strict_json_decoder_rejects_duplicate_keys_and_preserves_empty_types(): void
    {
        $decoder = new StrictJsonDecoder;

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
    public function test_p3_inspector_corpus_explicit_vs_heuristic_with_kill_switch(): void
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
        $compiler = new BladeCompiler(new Filesystem, $this->workDir.'/p3-views');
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
                'preview' => ! $isPublicFixture,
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

        $evaluator = new InspectorEvaluator;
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
    public function test_preview_ticket_lifecycle_reorder_substitution_and_all_active_overrides(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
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
            $viewer = app(Viewer::class);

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
            self::assertStringContainsString('data-flex-ref=', $ticket1->html);
            self::assertStringNotContainsString('data-flex-preview-ref=', $ticket1->html);
            self::assertStringNotContainsString('data-flex-item-ref=', $ticket1->html);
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
            $pubRender = (new RenderPage)->handle(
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
            self::assertStringNotContainsString('data-flex-ref', $pubRender->html);
            self::assertStringNotContainsString($ticket1->token, $pubRender->html);

            // Single-use HTML preview redemption succeeds once and rejects second use (410 preview_ticket_used)!
            $redeemed = $issuer->redeemHtml($this->siteA, $viewer, $ticketAgency->token, 'sess-editor-1');
            self::assertSame(IssuePreview::SECURITY_HEADERS, $redeemed['headers']);
            try {
                $issuer->redeemHtml($this->siteA, $viewer, $ticketAgency->token, 'sess-editor-1');
                self::fail('Expected 410 preview_ticket_used on second HTML redemption');
            } catch (ContentException $e) {
                self::assertSame('preview_ticket_used', $e->errorCode);
                self::assertSame(410, $e->httpStatus);
            }

            // Extract data-flex-ref directly from rendered DOM <li data-flex-item-key="info1"> (NOT array scan)!
            $itemMarker = $this->extractDomRefByItemKey($ticketAgency->html, 'info1');
            self::assertNotNull($itemMarker, 'Rendered DOM row for info1 must expose data-flex-ref');
            $t = $selector->handle($this->siteA, $viewer, new PreviewSelection($ticketAgency->token, $itemMarker, 'sess-editor-1', itemKey: 'info1'));
            self::assertTrue($t->matched);
            self::assertSame('front-7', $t->instance);
            self::assertSame(['front-7'], $t->instanceChain);
            self::assertSame('limit', $t->fieldId);
            self::assertSame('info1', $t->itemKey);
            self::assertSame('studio.pickup-points', $t->definition);
            self::assertSame('studio.pickup-points', $t->sourceLink);
            self::assertTrue($t->editable);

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

            // Valid click on reordered d3 extracted from DOM resolves to exact front-7 with itemKey=info1!
            $reorderedDomRef = $this->extractDomRefByItemKey($ticket3->html, 'info1');
            self::assertNotNull($reorderedDomRef);
            $tReordered = $selector->handle($this->siteA, $viewer, new PreviewSelection($ticket3->token, $reorderedDomRef, 'sess-editor-1', 'https://a.test', 'info1'));
            self::assertSame('front-7', $tReordered->instance);
            self::assertSame('limit', $tReordered->fieldId);
            self::assertSame('info1', $tReordered->itemKey);
            self::assertSame(3, $tReordered->draftVersion);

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
    public function test_http_boundary_order_auth_domain_site_before_payload_validation(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $store = new PreviewTicketStore;
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);

        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $this->asStaffA(function () use ($saver, $docR8): void {
            $saver->handle($this->siteA, app(Viewer::class), new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'http-seed', []), initialDocument: $docR8);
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

        $dispatch = function (string $method, string $url, string $rawJson, array $headers = []) use ($router): Response {
            $req = Request::create($url, $method, [], $this->previewSessionCookies('http-sess-1'), [], ['CONTENT_TYPE' => 'application/json'], $rawJson);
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
        ], JSON_THROW_ON_ERROR));
        self::assertSame(200, $resPrevIssue->getStatusCode());
        $prevMeta = json_decode((string) $resPrevIssue->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $httpToken = (string) $prevMeta['token'];

        $resPrevHtml = $dispatch('GET', 'https://a.test/preview/'.$httpToken, '');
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
        $refNodes = $xpath->query('//*[@data-flex-ref]');
        self::assertNotFalse($refNodes);
        self::assertGreaterThanOrEqual(1, $refNodes->length);
        $firstEl = $refNodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $firstEl);
        $firstMarker = $firstEl->getAttribute('data-flex-ref');
        self::assertStringStartsWith('m_', $firstMarker);

        // Second GET on same single-use preview ticket -> 410 preview_ticket_used!
        $resPrevReuse = $dispatch('GET', 'https://a.test/preview/'.$httpToken, '');
        self::assertSame(410, $resPrevReuse->getStatusCode());
        self::assertSame('preview_ticket_used', json_decode((string) $resPrevReuse->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(self::SITE_A, end($logged)['site']);

        // POST /admin/content/preview/select resolves verified FieldTarget!
        $resSel = $dispatch('POST', 'https://a.test/admin/content/preview/select', json_encode([
            'ticket' => $httpToken,
            'marker' => $firstMarker,
        ], JSON_THROW_ON_ERROR));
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
    public function test_atomic_revision_references_rollback_and_incoming_impact464888(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $collector = new CollectReferences;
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

        $this->asStaffA(function () use ($saver, $sealer, $rows, $validator, $collector, $mapper, $snapshot, $docR7, $docPromo, $docWeekly1, $docMenu): void {
            $viewer = app(Viewer::class);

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
            $impact = new ImpactPreview;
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
    public function test_rollback_discard_draft_restore_revision_and_keyboard_protocol(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper(
            $this->registry,
            sharedSections: ['weekly' => ['revision' => 'w2', 'values' => ['limit' => 8]]],
            themeDefaultsByBlock: ['studio.pickup-points' => ['limit' => 3]],
        );
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $sealer = new SealRevision($rows, $validator);
        $store = new PreviewTicketStore;
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($saver, $sealer, $rows, $mapper, $issuer, $selector, $docR8): void {
            $viewer = app(Viewer::class);

            // 1. Soft-discard unconfirmed draft via SaveDraft::discardDraft with expectedVersion:
            //    before (no active draft) -> dirty (d1 saved) -> discard (version=2 tombstone, readDraft===null) ->
            //    recreate yields version=3 (> 2) so stale d1 can never apply!
            $docKey = new DocumentKey($this->siteA, 'delivery', 'ru');
            self::assertNull($rows->readDraft($this->siteA, $docKey));
            $beforeRevHash = $this->dbSnapshot()['cms_revisions'];
            $beforeRefHash = $this->dbSnapshot()['cms_references'];

            $rInit = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'b-draft-1', []), initialDocument: $docR8);
            self::assertSame(1, $rInit->version);
            self::assertNotNull($rows->readDraft($this->siteA, $docKey));

            $tombstoneVersion = $saver->discardDraft($this->siteA, $viewer, $docKey, expectedVersion: 1, operationKey: 'b-discard-1');
            self::assertSame(2, $tombstoneVersion);
            self::assertNull($rows->readDraft($this->siteA, $docKey));
            self::assertSame($beforeRevHash, $this->dbSnapshot()['cms_revisions']);
            self::assertSame($beforeRefHash, $this->dbSnapshot()['cms_references']);
            $freshTombstone = $this->readRowsInFreshConnection('cms_drafts', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
            ]);
            self::assertCount(1, $freshTombstone);
            self::assertSame(2, (int) $freshTombstone[0]['version']);
            self::assertTrue(json_decode((string) $freshTombstone[0]['document'], true, flags: JSON_THROW_ON_ERROR)['discarded'] ?? false);

            // 2. Restore a new copy from previous revision: recreate (d3) & seal r1 (limit=4), reset & seal r2 (inherited), restore r3 from r1 (limit=4)!
            $recreated = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'b-rev-1', []), initialDocument: $docR8);
            self::assertSame(3, $recreated->version, 'Recreated draft after soft-discard MUST advance past tombstone version');
            $rev1 = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 3));
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 3, 'b1-studio-1', 'b-rev-2', [
                ['op' => 'reset_field', 'instance' => 'front-7', 'fieldId' => 'limit'],
            ]));
            $rev2 = $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 4));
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

    public function test_scope_tickets_clean_and_epoch_close_drain_reopen(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $store = new PreviewTicketStore;
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $oldTicket = '';
        $oldMarker = '';
        $oldScope = $this->siteA;

        $this->asStaffA(function () use ($saver, $issuer, $docR8, &$oldTicket, &$oldMarker): void {
            $viewer = app(Viewer::class);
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
            $viewer = app(Viewer::class);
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
        yield 'more than 64 placements' => ['too_many_placements', 'too_many_placements', 422];
        yield 'nesting depth > 4' => ['max_depth_exceeded', 'max_depth_exceeded', 422];
        yield 'section cycle A->B->A' => ['section_cycle', 'section_cycle', 422];
        yield 'cross-site siteId spoof in JSON' => ['site_mismatch', 'site_mismatch', 404];
        yield 'script tag code injection in heading' => ['code_injection', 'field_out_of_range', 422];
        yield 'path traversal in image fileRef' => ['path_traversal_image', 'invalid_image_ref', 422];
        yield 'javascript href in menu link' => ['js_href_menu', 'invalid_link_href', 422];
    }

    #[DataProvider('negativeDocumentBoundaryCases')]
    public function test_negative_document_boundary_injections(string $case, string $expectedCode, int $expectedStatus): void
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
            $viewer = app(Viewer::class);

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
                        for ($i = 1; $i <= 65; $i++) {
                            $many[] = new Placement("p-{$i}", 'core.text-media', 1, 'default', null, ['heading' => "H{$i}", 'text' => "T{$i}"]);
                        }
                        $doc = new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($this->siteA, 'delivery', 'ru'), 1, null, new PageBody(null, 'delivery', [], ['main' => new Slot('main', $many)]));
                        $validator->handle($this->siteA, $viewer, $doc);
                        break;

                    case 'max_depth_exceeded':
                        $lvl5 = new Placement('b5', 'core.box', 1, 'default', null, ['title' => 'L5']);
                        $lvl4 = new Placement('b4', 'core.box', 1, 'default', null, ['title' => 'L4'], ['inner' => new Slot('inner', [$lvl5])]);
                        $lvl3 = new Placement('b3', 'core.box', 1, 'default', null, ['title' => 'L3'], ['inner' => new Slot('inner', [$lvl4])]);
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
                        new ImageUse('../../etc/passwd', 'alt', false);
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

    /**
     * Extracts the `data-flex-ref` attribute directly from the rendered DOM `<li>` matching `data-flex-item-key`.
     */
    private function extractDomRefByItemKey(string $html, string $itemKey): ?string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query(sprintf('//li[@data-flex-item-key="%s" and @data-flex-ref]', $itemKey));
        if ($nodes === false || $nodes->length !== 1) {
            return null;
        }
        $el = $nodes->item(0);

        return $el instanceof \DOMElement ? $el->getAttribute('data-flex-ref') : null;
    }

    /**
     * T09-R1-01 (critical): Stale discard d1 over d2 returns 409 and preserves d2;
     * discarding d2 and recreating produces version > 2 so late d1 commands remain rejected (409).
     */
    public function test_r2_discard_draft_optimistic_lock_and_monotonic_generation_on_pg17(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $key = new DocumentKey($this->siteA, 'delivery', 'ru');

        $this->asStaffA(function () use ($saver, $rows, $docR8, $key): void {
            $viewer = app(Viewer::class);

            // A opens/creates d1 (limit=4)
            $r1 = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-01-d1', []), initialDocument: $docR8);
            self::assertSame(1, $r1->version);

            // B saves d2 (limit=8)
            $r2 = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'r1-01-d2', [
                ['op' => 'set_field', 'instance' => 'front-7', 'fieldId' => 'limit', 'value' => 8],
            ]));
            self::assertSame(2, $r2->version);

            // A sends stale discardDraft(expectedVersion=1) over d2 -> 409 stale_draft, d2 intact!
            $beforeStale = $this->dbSnapshot();
            try {
                $saver->discardDraft($this->siteA, $viewer, $key, expectedVersion: 1, operationKey: 'r1-01-stale-discard');
                self::fail('Expected 409 stale_draft when discarding d1 over d2');
            } catch (ContentException $e) {
                self::assertSame('stale_draft', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
            self::assertSame($beforeStale, $this->dbSnapshot());

            // Verify d2 (limit=8) intact on fresh PG connection (distinct PID)
            $freshD2 = $this->readRowsInFreshConnection('cms_drafts', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
                'locale' => 'ru',
            ]);
            self::assertSame(2, (int) $freshD2[0]['version']);
            self::assertSame(8, json_decode((string) $freshD2[0]['document'], true, flags: JSON_THROW_ON_ERROR)['slots']['main'][1]['overrides']['limit']);

            // B discards d2 with matching expectedVersion=2 -> tombstone version=3, readDraft() === null
            $tombstone = $saver->discardDraft($this->siteA, $viewer, $key, expectedVersion: 2, operationKey: 'r1-01-discard-d2');
            self::assertSame(3, $tombstone);
            self::assertNull($rows->readDraft($this->siteA, $key));

            // Recreate draft with expectedVersion=0 -> version MUST be > 2 (specifically 4)!
            $recreated = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-01-recreate', [
                ['op' => 'set_field', 'instance' => 'front-7', 'fieldId' => 'limit', 'value' => 9],
            ]), initialDocument: $docR8);
            self::assertGreaterThan(2, $recreated->version);
            self::assertSame(4, $recreated->version);

            // Late command from old tab A targeting d1 (or d2) MUST be rejected with 409 stale_draft!
            $beforeLate = $this->dbSnapshot();
            foreach ([1, 2] as $staleVer) {
                try {
                    $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', $staleVer, 'b1-studio-1', "r1-01-late-{$staleVer}", [
                        ['op' => 'set_field', 'instance' => 'front-7', 'fieldId' => 'limit', 'value' => 5],
                    ]));
                    self::fail("Expected 409 stale_draft for late d{$staleVer} after recreate");
                } catch (ContentException $e) {
                    self::assertSame('stale_draft', $e->errorCode);
                    self::assertSame(409, $e->httpStatus);
                }
            }
            self::assertSame($beforeLate, $this->dbSnapshot());
        });

        $this->assertCleanScopeTickets();
    }

    /**
     * T09-R1-02 + T09-R1-03 + T09-R1-06:
     * - R1-02: initialDocument DocumentKey / NodeKind / initial version mismatch -> 422, 0 inserts.
     * - R1-03: same operationKey with delivery-r7 vs delivery-r8 (and spoofed inputHash) -> 409 idempotency_conflict.
     * - R1-06: reset unknown field, foreign schemaRef, unknown section field -> 422; empty operations=[] on existing draft keeps version.
     */
    public function test_r2_initial_identity_idempotency_hash_and_operation_validation(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);

        $docR7 = $this->loadFixtureDocument($this->siteA, 'delivery-r7.json', NodeKind::Page, draftVersion: 0);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $docPromo = $this->loadFixtureDocument($this->siteA, 'promo-r2.json', NodeKind::Page, draftVersion: 0);
        $docSection = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, 'delivery', 'ru'), 0, null, new SectionBody(['limit' => 6]));
        $docBadVersion = $docR8->withBody($docR8->body, 5);

        $this->asStaffA(function () use ($saver, $docR7, $docR8, $docPromo, $docSection, $docBadVersion): void {
            $viewer = app(Viewer::class);

            // T09-R1-02: mismatched nodeId (promo/ru doc passed to delivery/ru command), wrong kind, non-zero initial version -> 422, 0 inserts!
            $before02 = $this->dbSnapshot();
            foreach ([
                ['doc' => $docPromo, 'code' => 'document_key_mismatch'],
                ['doc' => $docSection, 'code' => 'node_kind_mismatch'],
                ['doc' => $docBadVersion, 'code' => 'invalid_initial_document_version'],
            ] as $i => $case) {
                try {
                    $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', "r1-02-{$i}", []), initialDocument: $case['doc']);
                    self::fail("Expected 422 {$case['code']}");
                } catch (ContentException $e) {
                    self::assertSame($case['code'], $e->errorCode);
                    self::assertSame(422, $e->httpStatus);
                }
            }
            self::assertSame($before02, $this->dbSnapshot());
            self::assertSame([], $this->readRowsInFreshConnection('cms_drafts', ['site_id' => $this->siteA->siteId]));

            // T09-R1-03: Initial save with delivery-r7 under opKey 'r1-03-k1'
            $r7Receipt = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-03-k1', []), initialDocument: $docR7);
            self::assertSame(1, $r7Receipt->version);
            self::assertFalse($r7Receipt->replayed);

            // Exact replay with delivery-r7 -> replayed=true, version=1
            $r7Replay = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-03-k1', []), initialDocument: $docR7);
            self::assertTrue($r7Replay->replayed);
            self::assertSame(1, $r7Replay->version);

            // Same opKey with delivery-r8 (different initialDocument!) -> 409 idempotency_conflict
            $before03 = $this->dbSnapshot();
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-03-k1', []), initialDocument: $docR8);
                self::fail('Expected 409 idempotency_conflict when initialDocument differs');
            } catch (ContentException $e) {
                self::assertSame('idempotency_conflict', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }

            // Same opKey with delivery-r8 AND spoofed inputHash copied from r7Receipt -> 409 idempotency_conflict!
            try {
                $saver->handle(
                    $this->siteA,
                    $viewer,
                    new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-03-k1', [], inputHash: $r7Receipt->inputHash),
                    initialDocument: $docR8,
                );
                self::fail('Expected 409 idempotency_conflict when client spoofs inputHash');
            } catch (ContentException $e) {
                self::assertSame('idempotency_conflict', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
            self::assertSame($before03, $this->dbSnapshot());

            // T09-R1-06:
            // (a) reset unknown field front-7.unknown -> 422 unknown_field
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'r1-06-reset-unk', [
                    ['op' => 'reset_field', 'instance' => 'front-7', 'fieldId' => 'unknown'],
                ]));
                self::fail('Expected 422 unknown_field for reset front-7.unknown');
            } catch (ContentException $e) {
                self::assertSame('unknown_field', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }

            // (b) edit intro-2.heading (core.text-media) with foreign schemaRef pickup-points-v1 -> 422 schema_ref_mismatch
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'pickup-points-v1', 'r1-06-bad-schema', [
                    ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Wrong schema'],
                ]));
                self::fail('Expected 422 schema_ref_mismatch for intro-2 with pickup-points-v1');
            } catch (ContentException $e) {
                self::assertSame('schema_ref_mismatch', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }

            // (c) empty operations=[] on existing draft d1 MUST NOT increment version or write DB!
            $noOp = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'r1-06-empty', []));
            self::assertSame(1, $noOp->version);
            self::assertSame($before03, $this->dbSnapshot());

            // (d) set_section_values with unknown field on shared section weekly -> 422 unknown_field
            $docWeekly = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($this->siteA, 'weekly', 'ru'), 0, null, new SectionBody(['limit' => 6]));
            $saver->handle($this->siteA, $viewer, new DraftPatch('weekly', 'ru', 0, 'b1-studio-1', 'r1-06-w-seed', []), initialDocument: $docWeekly);
            $beforeSecNeg = $this->dbSnapshot();
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('weekly', 'ru', 1, 'b1-studio-1', 'r1-06-w-unk', [
                    ['op' => 'set_section_values', 'values' => ['unknownSecret' => 'x']],
                ]));
                self::fail('Expected 422 unknown_field for unknown shared section field');
            } catch (ContentException $e) {
                self::assertSame('unknown_field', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
            self::assertSame($beforeSecNeg, $this->dbSnapshot());
        });

        $this->assertCleanScopeTickets();
    }

    /**
     * T09-R1-09: Empty JSON object `{}` in list field `tags` via working `StrictJsonDecoder::decodeObject()`
     * MUST be rejected with 422 (NOT converted to `[]`!), while `[]` succeeds.
     */
    public function test_r2_strict_json_decoder_preserves_empty_object_vs_list_in_working_path(): void
    {
        $this->seedStandardNodes($this->siteA);
        $extraSchemas = [
            'core.explicit-empty' => [
                'key' => 'core.explicit-empty',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['main'],
                'allowedVariants' => ['default'],
                'fields' => [
                    'tags' => ['type' => 'list', 'required' => false, 'default' => ['a']],
                ],
            ],
        ];
        $decoder = new StrictJsonDecoder;
        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);

        $jsonWithEmptyObject = json_encode([
            'format' => 1,
            'schemaVersion' => 1,
            'siteId' => $this->siteA->siteId,
            'nodeId' => 'delivery',
            'locale' => 'ru',
            'slug' => 'delivery',
            'seo' => new stdClass,
            'slots' => [
                'main' => [[
                    'instance' => 'exp-1',
                    'type' => 'core.explicit-empty',
                    'schemaVersion' => 1,
                    'variant' => 'default',
                    'overrides' => ['tags' => new stdClass],
                ]],
            ],
        ], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"tags":{}', $jsonWithEmptyObject);

        $decodedBad = $decoder->decodeObject($jsonWithEmptyObject);
        self::assertInstanceOf(stdClass::class, $decodedBad['slots']['main'][0]['overrides']['tags']);

        $this->asStaffA(function () use ($validator, $decoder, $decodedBad, $jsonWithEmptyObject): void {
            $viewer = app(Viewer::class);

            $docBad = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $decodedBad, 1);
            try {
                $validator->handle($this->siteA, $viewer, $docBad);
                self::fail('Expected 422 field_out_of_range when tags is JSON object {}');
            } catch (ContentException $e) {
                self::assertSame('field_out_of_range', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }

            // Contrast: [] in tags is valid and passes ValidateDocument!
            $jsonWithEmptyList = str_replace('"tags":{}', '"tags":[]', $jsonWithEmptyObject);
            $decodedGood = $decoder->decodeObject($jsonWithEmptyList);
            self::assertSame([], $decodedGood['slots']['main'][0]['overrides']['tags']);
            $docGood = DraftDocument::fromEnvelopeArray($this->siteA, NodeKind::Page, $decodedGood, 1);
            $validated = $validator->handle($this->siteA, $viewer, $docGood);
            self::assertSame([], $validated->document->body->slots['main']->placements[0]->overrides['tags']);
        });
    }

    /** @return array<string, string> */
    private function previewSessionCookies(string $sessionId, ?Application $application = null): array
    {
        $application ??= app();
        $cookieName = (string) $application->make('config')->get('session.cookie');
        $encrypter = $application->make('encrypter');

        return [$cookieName => $encrypter->encrypt(
            CookieValuePrefix::create($cookieName, $encrypter->getKey()).hash('sha1', $sessionId), false,
        )];
    }

    /**
     * T09-R1-10 + T09-R1-11 + T09-R1-12:
     * - R1-10: Real Livewire EditPage component + provider-registered HTTP routes (edit, variant, reorder, save, preview, focus restore).
     * - R1-11: POST preview -> 1st GET preview/{ticket} (200) -> 2nd GET preview/{ticket} (410) across SEPARATE Application instances!
     * - R1-12: IssuePreview via ContentRoutes & EditPage with automatic T07 RecordSnapshot and limit=1 on BOTH
     *   themes/agency/default AND projects/s1/compact overrides: DOM data-flex-ref click -> front-7.limit + itemKey, hidden rows absent!
     */
    public function test_r2_livewire_edit_page_separate_app_preview_tickets_and_dom_overrides_with_limit1(): void
    {
        $this->seedStandardNodes($this->siteA);
        $snapshot = $this->makePickupSnapshotFixture($this->siteA);
        $this->app->instance(RecordSnapshot::class, $snapshot);

        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $this->asStaffA(function () use ($docR8): void {
            app(SaveDraft::class)->handle(
                $this->siteA,
                app(Viewer::class),
                new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r2-lw-seed', []),
                initialDocument: $docR8,
            );
        });

        // 1. T09-R1-10: Real Livewire component test + provider-registered HTTP editor route (NO manual ContentRoutes->register!)
        $reqEditor = Request::create('https://a.test/admin/content/editor/delivery?theme=agency&siteAlias=s1', 'GET');
        $reqEditor->cookies->add($this->previewSessionCookies('lw-sess-1'));
        auth()->guard()->setUser($this->editorA);
        app()->instance('request', $reqEditor);
        $editorHttpRes = app('router')->dispatch($reqEditor);
        self::assertSame(200, $editorHttpRes->getStatusCode());
        $editorHtml = (string) $editorHttpRes->getContent();
        self::assertStringContainsString('</html>', $editorHtml);
        self::assertStringContainsString('wire:snapshot', $editorHtml);
        self::assertStringContainsString('wire:submit.prevent="save"', $editorHtml);
        self::assertStringContainsString('data-input="intro-2.heading"', $editorHtml);
        self::assertStringContainsString('data-variant-select="front-7"', $editorHtml);
        $editorDom = HTMLDocument::createFromString($editorHtml, LIBXML_NOERROR);
        self::assertGreaterThanOrEqual(1, $editorDom->getElementsByTagName('script')->length);
        foreach ($editorDom->getElementsByTagName('script') as $scriptNode) {
            self::assertStringContainsString('livewire', strtolower((string) $scriptNode->getAttribute('src')));
        }

        // Livewire::test(EditPage::class) exercises real Livewire dehydration/rehydration across actions!
        $this->asStaffA(function (): void {
            $component = Livewire::test(EditPage::class, [
                'nodeId' => 'delivery',
                'locale' => 'ru',
                'theme' => 'agency',
                'siteAlias' => 's1',
            ]);
            $component
                ->assertSee('delivery · Черновик d1')
                ->assertSeeHtml('data-input="intro-2.heading"')
                ->call('setLocalField', 'intro-2', 'heading', 'Заголовок из Livewire', 'local')
                ->call('setVariant', 'main', 'front-7', 'default')
                ->call('moveBlock', 'main', 'intro-2', 1)
                ->assertSet('focusInstance', 'intro-2')
                ->assertSet('focusControl', 'block:intro-2')
                ->call('save', 'lw-save-d2')
                ->assertSet('status', 'accepted')
                ->assertSet('focusInstance', 'intro-2')
                ->call('preview')
                ->assertSet('activePane', 'preview')
                ->assertSeeHtml('data-preview-pane="true"');

            $saved = app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($saved);
            self::assertSame(2, $saved->version);
            self::assertSame(['front-7', 'intro-2'], array_map(static fn (Placement $p): string => $p->instance, $saved->body->slots['main']->placements));
            self::assertSame('default', $saved->body->slots['main']->placements[0]->variant);
            self::assertSame('Заголовок из Livewire', $saved->body->slots['main']->placements[1]->overrides['heading']);
        });

        // 2. T09-R1-12: Set limit=1 and verify BOTH agency/default AND s1/compact through ContentRoutes with auto T07 snapshot!
        $this->asStaffA(function (): void {
            $viewer = app(Viewer::class);
            // d3: limit=1, variant=default (themes/agency/blocks/studio.pickup-points/default.blade.php)
            app(SaveDraft::class)->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 2, 'b1-studio-1', 'r2-limit1-agency', [
                ['op' => 'set_field', 'instance' => 'front-7', 'fieldId' => 'limit', 'value' => 1],
            ]));
        });

        // T09-R1-11 + R1-12 across SEPARATE Laravel Application instances (app1 POST -> app2 GET 200 -> app3 GET 410)!
        $issueHttpOnFreshApp = function (int $draftVersion, string $sessionId): array {
            $app = $this->createApplication();
            $app->instance(BlockRegistry::class, $this->registry);
            $app->instance(RecordSnapshot::class, $this->makePickupSnapshotFixture($this->siteA));
            $app->make('auth')->guard()->setUser($this->editorA);
            $req = Request::create(
                'https://a.test/admin/content/preview/delivery',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['version' => 'd'.$draftVersion, 'locale' => 'ru', 'theme' => 'agency', 'siteAlias' => 's1'], JSON_THROW_ON_ERROR),
            );
            $req->cookies->add($this->previewSessionCookies($sessionId, $app));
            $app->instance('request', $req);
            $res = $app->make('router')->dispatch($req);
            self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());

            return json_decode((string) $res->getContent(), true, flags: JSON_THROW_ON_ERROR);
        };

        $redeemOnFreshApp = function (string $token, string $sessionId): Response {
            $app = $this->createApplication();
            $app->instance(BlockRegistry::class, $this->registry);
            $app->make('auth')->guard()->setUser($this->editorA);
            $req = Request::create('https://a.test/preview/'.$token, 'GET');
            $req->cookies->add($this->previewSessionCookies($sessionId, $app));
            $app->instance('request', $req);

            return $app->make('router')->dispatch($req);
        };

        $selectOnFreshApp = function (string $token, string $marker, string $itemKey, string $sessionId): Response {
            $app = $this->createApplication();
            $app->instance(BlockRegistry::class, $this->registry);
            $app->make('auth')->guard()->setUser($this->editorA);
            $req = Request::create(
                'https://a.test/admin/content/preview/select',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['ticket' => $token, 'marker' => $marker, 'itemKey' => $itemKey], JSON_THROW_ON_ERROR),
            );
            $req->cookies->add($this->previewSessionCookies($sessionId, $app));
            $app->instance('request', $req);

            return $app->make('router')->dispatch($req);
        };

        // Check override 1: themes/agency/default with limit=1
        $metaAgency = $issueHttpOnFreshApp(3, 'cross-app-sess-1');
        $get1 = $redeemOnFreshApp((string) $metaAgency['token'], 'cross-app-sess-1');
        self::assertSame(200, $get1->getStatusCode(), '1st GET on separate app MUST succeed (200)');
        $htmlAgency = (string) $get1->getContent();
        self::assertStringContainsString('pickup--agency', $htmlAgency);
        $refInfo1Agency = $this->extractDomRefByItemKey($htmlAgency, 'info1');
        self::assertNotNull($refInfo1Agency, 'info1 MUST be rendered with data-flex-ref in agency/default');
        self::assertNull($this->extractDomRefByItemKey($htmlAgency, 'info2'), 'Hidden row info2 MUST NOT be rendered when limit=1');

        // 2nd GET on ANOTHER separate app -> 410 preview_ticket_used!
        $get2 = $redeemOnFreshApp((string) $metaAgency['token'], 'cross-app-sess-1');
        self::assertSame(410, $get2->getStatusCode(), '2nd GET on separate app MUST fail (410 Gone)');
        self::assertSame('preview_ticket_used', json_decode((string) $get2->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);

        // Verify hidden row info2 is NOT in server marker map either!
        $storedRecord = app(PreviewTicketStore::class)->get((string) $metaAgency['token']);
        self::assertNotNull($storedRecord);
        $mappedItemKeys = array_values(array_filter(array_column($storedRecord['markers'], 'itemKey')));
        self::assertSame(['info1'], $mappedItemKeys, 'Server marker map MUST contain only rendered rows (info1), never hidden info2');

        // Click DOM data-flex-ref on separate app -> resolves front-7.limit + itemKey=info1!
        $selAgency = $selectOnFreshApp((string) $metaAgency['token'], $refInfo1Agency, 'info1', 'cross-app-sess-1');
        self::assertSame(200, $selAgency->getStatusCode());
        $selBody = json_decode((string) $selAgency->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($selBody['matched']);
        self::assertSame('front-7', $selBody['instance']);
        self::assertSame('limit', $selBody['fieldId']);
        self::assertSame('info1', $selBody['itemKey']);

        // Check override 2: projects/s1/compact with limit=1
        $this->asStaffA(function (): void {
            app(SaveDraft::class)->handle($this->siteA, app(Viewer::class), new DraftPatch('delivery', 'ru', 3, 'b1-studio-1', 'r2-limit1-compact', [
                ['op' => 'set_variant', 'instance' => 'front-7', 'variant' => 'compact'],
            ]));
        });
        $metaCompact = $issueHttpOnFreshApp(4, 'cross-app-sess-2');
        $getCompact = $redeemOnFreshApp((string) $metaCompact['token'], 'cross-app-sess-2');
        self::assertSame(200, $getCompact->getStatusCode());
        $htmlCompact = (string) $getCompact->getContent();
        self::assertStringContainsString('pickup--compact', $htmlCompact);
        $refInfo1Compact = $this->extractDomRefByItemKey($htmlCompact, 'info1');
        self::assertNotNull($refInfo1Compact, 'info1 MUST be rendered with data-flex-ref in s1/compact');
        self::assertNull($this->extractDomRefByItemKey($htmlCompact, 'info2'), 'Hidden row info2 MUST NOT be rendered in s1/compact when limit=1');

        $selCompact = $selectOnFreshApp((string) $metaCompact['token'], $refInfo1Compact, 'info1', 'cross-app-sess-2');
        self::assertSame(200, $selCompact->getStatusCode());
        $selCompactBody = json_decode((string) $selCompact->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('front-7', $selCompactBody['instance']);
        self::assertSame('limit', $selCompactBody['fieldId']);
        self::assertSame('info1', $selCompactBody['itemKey']);

        // Restore main test app container instance cleanly
        $this->app->make('auth')->guard()->setUser($this->editorA);
        $this->assertCleanScopeTickets();
    }

    /**
     * T09-R1-13: Recursive ImpactPreview finds nested weekly (`grp-1 -> items -> child-1`) AND two placements
     * on the same page without overwriting; EditPage confirms scope across 4/6 -> 4/8 -> 8/8!
     */
    public function test_r2_recursive_impact_preview_and_edit_page_scope_confirmation(): void
    {
        $this->seedStandardNodes($this->siteA);
        $nestedPage = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->siteA, 'delivery', 'ru'),
            version: 1,
            baseRevision: 8,
            body: new PageBody(
                parentId: null,
                slug: 'delivery',
                seo: [],
                slots: [
                    'main' => new Slot('main', [
                        new Placement('front-7', 'studio.pickup-points', 1, 'compact', 'weekly', ['limit' => 4]),
                        new Placement('front-8', 'studio.pickup-points', 1, 'compact', 'weekly', []),
                        new Placement('grp-1', 'core.group', 1, 'default', null, [], [
                            'items' => new Slot('items', [
                                new Placement('child-1', 'studio.pickup-points', 1, 'default', 'weekly', []),
                            ]),
                        ]),
                    ]),
                ],
            ),
        );
        $promoPage = $this->loadFixtureDocument($this->siteA, 'promo-r2.json', NodeKind::Page, draftVersion: 1);

        $impact = new ImpactPreview;
        $acceptsLimit = static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12;
        $res = $impact->compareSharedSection('weekly', 'limit', [$nestedPage, $promoPage], ['limit' => 6], ['limit' => 8], $acceptsLimit);

        self::assertSame(['/delivery', '/promo'], $res['connectedPages']);
        self::assertSame(['/delivery', '/promo'], $res['changedPages']);
        self::assertCount(4, $res['affectedPlacements'], 'All 4 placements (front-7, front-8, child-1, promo.front-9) MUST be reported');
        self::assertSame(4, $res['effectiveByPlacement']['delivery:front-7']);
        self::assertSame(8, $res['effectiveByPlacement']['delivery:front-8']);
        self::assertSame(8, $res['effectiveByPlacement']['delivery:child-1']);
        self::assertSame(8, $res['effectiveByPlacement']['promo:promo-2']);
        self::assertSame(['grp-1', 'child-1'], $res['affectedPlacements'][2]['instanceChain']);
        self::assertCount(1, $res['exceptions']);
        self::assertSame('front-7', $res['exceptions'][0]['instance']);

        // EditPage panel computes & confirms scale across 4/6 -> 4/8 -> 8/8!
        $deliveryR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 1);
        $deliveryR9 = $this->loadFixtureDocument($this->siteA, 'delivery-r9.json', NodeKind::Page, draftVersion: 2);
        $this->asStaffA(function () use ($deliveryR8, $deliveryR9, $promoPage): void {
            $panel = new EditPage;

            $s46 = $panel->computeSectionImpact('weekly', 'limit', ['limit' => 6], ['limit' => 6], [$deliveryR8, $promoPage]);
            self::assertSame(['delivery' => 4, 'promo' => 6], $s46['effectiveByPage']);
            self::assertFalse($panel->scopeConfirmed);

            $s48 = $panel->computeSectionImpact('weekly', 'limit', ['limit' => 6], ['limit' => 8], [$deliveryR8, $promoPage]);
            self::assertSame(['delivery' => 4, 'promo' => 8], $s48['effectiveByPage']);
            $panel->confirmScope();
            self::assertTrue($panel->scopeConfirmed);
            self::assertSame(['delivery' => 4, 'promo' => 8], $panel->confirmedScopePayload['effectiveByPage']);
            self::assertCount(1, $panel->confirmedScopePayload['exceptions']);

            $s88 = $panel->computeSectionImpact('weekly', 'limit', ['limit' => 8], ['limit' => 8], [$deliveryR9, $promoPage]);
            self::assertSame(['delivery' => 8, 'promo' => 8], $s88['effectiveByPage']);
            $panel->confirmScope();
            self::assertSame([], $panel->confirmedScopePayload['exceptions']);
            self::assertSame(['delivery' => 8, 'promo' => 8], $panel->confirmedScopePayload['effectiveByPage']);
        });
    }

    /**
     * T09-R1-14: Fault injection on 2nd INSERT inside standalone DocumentRows::rebuildReferences() on PG17
     * MUST roll back the DELETE + 1st INSERT atomically, leaving all 3 original references intact!
     */
    public function test_r2_standalone_rebuild_references_rolls_back_atomically_on_second_insert_failure(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows;
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $sealer = new SealRevision($rows, $validator);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $revKey = $this->asStaffA(function () use ($saver, $sealer, $docR8): RevisionKey {
            $viewer = app(Viewer::class);
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-14-seed', []), initialDocument: $docR8);

            return $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 1));
        });

        // Confirm 3 original references (file, section, collection) exist before standalone rebuild!
        $beforeRefs = $rows->readReferences($this->siteA, $revKey)->toArray();
        self::assertCount(3, $beforeRefs);
        self::assertSame(['file', 'section', 'collection'], array_column($beforeRefs, 'kind'));

        // Build a corrupted ReferenceSet whose 1st entry succeeds (ordinal=1) and 2nd entry duplicates ordinal=1
        // -> triggers real PG PK unique violation (23505) on 2nd INSERT!
        $sourceKey = $revKey->sourceKey(NodeKind::Page);
        $failingSet = new ReferenceSet([
            new ReferenceEntry($sourceKey, ['instance' => 'intro-2'], 'image', 'file', 'f7', 1),
            new ReferenceEntry($sourceKey, ['instance' => 'front-7'], 'preset', 'section', 'weekly', 1),
        ]);

        try {
            $rows->rebuildReferences($this->siteA, $revKey, $failingSet);
            self::fail('Expected QueryException on duplicate ordinal in 2nd INSERT');
        } catch (QueryException $e) {
            self::assertSame('23505', (string) $e->getCode(), 'Expected PostgreSQL unique_violation 23505');
        }

        // Verify in a fresh PG connection (distinct PID) that ALL 3 original references survived intact!
        $freshRefs = $this->readRowsInFreshConnection('cms_references', [
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'node_id' => 'delivery',
            'locale' => 'ru',
            'revision' => $revKey->revision,
        ]);
        self::assertCount(3, $freshRefs, 'Atomic rollback MUST preserve all 3 original references');
        self::assertSame($beforeRefs, $rows->readReferences($this->siteA, $revKey)->toArray());
        $this->assertCleanScopeTickets();
    }

    /**
     * T09-R1-10 (rev2):
     * 1. GET /admin/content/editor/{nodeId} MUST return a complete administrative HTML shell
     *    (`<!doctype html>`, `</html>`, CSRF meta, Livewire styles & script with `data-update-uri`, ZERO storefront JS).
     * 2. Real HTTP Livewire update (`POST /livewire-{hash}/update` via EndpointResolver::updatePath()) MUST execute
     *    EditPage actions (setLocalField + save) and commit d2 to PostgreSQL (verified in fresh PG connection/PID).
     * 3. Preview/public HTML (`GET /preview/{ticket}`) MUST still contain ZERO `<script` tags.
     * 4. Negative HTTP boundary probes on GET /admin/content/editor/{nodeId} (unknown host -> 404 site=null,
     *    unauthenticated -> 401 site=siteA, cross-site editorB -> 403 site=siteA) and revoked role on Livewire update -> denied.
     */
    public function test_rev2_admin_html_shell_livewire_assets_and_http_update(): void
    {
        $this->seedStandardNodes($this->siteA);
        $snapshot = $this->makePickupSnapshotFixture($this->siteA);
        $this->app->instance(RecordSnapshot::class, $snapshot);

        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $this->asStaffA(function () use ($docR8): void {
            app(SaveDraft::class)->handle(
                $this->siteA,
                app(Viewer::class),
                new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'rev2-r10-seed', []),
                initialDocument: $docR8,
            );
        });

        // Negative boundary checks BEFORE render on GET /admin/content/editor/delivery
        $deniedLogs = [];
        app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$deniedLogs): void {
            if ($event->message === 'content.denied') {
                $deniedLogs[] = $event->context;
            }
        });
        $beforeDenied = $this->dbSnapshot();

        // Unknown host -> 404 hidden, site: null, no HTML shell
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $resUnknownHost = $this->get('https://unknown.invalid/admin/content/editor/delivery');
        self::assertSame(404, $resUnknownHost->getStatusCode());
        self::assertSame('hidden', $resUnknownHost->json('code'));
        self::assertStringNotContainsString('</html>', (string) $resUnknownHost->getContent());

        // Unauthenticated on valid site -> 401 authentication_required, site: siteA
        $this->flushSession();
        $resUnauth = $this->get('https://a.test/admin/content/editor/delivery');
        self::assertSame(401, $resUnauth->getStatusCode());
        self::assertSame('authentication_required', $resUnauth->json('code'));
        self::assertStringNotContainsString('</html>', (string) $resUnauth->getContent());

        // Cross-site session cookie (editorB on siteA): SiteUserProvider refuses cross-site retrieval -> 401, site: siteA
        $this->withSession([auth()->guard()->getName() => $this->editorB->getAuthIdentifier()]);
        $resCrossSiteSession = $this->get('https://a.test/admin/content/editor/delivery');
        self::assertSame(401, $resCrossSiteSession->getStatusCode());
        self::assertSame('authentication_required', $resCrossSiteSession->json('code'));
        self::assertStringNotContainsString('</html>', (string) $resCrossSiteSession->getContent());

        // Cross-site SiteUser bound directly on siteA -> 403 forbidden, site: siteA
        $reqCrossSite = Request::create('https://a.test/admin/content/editor/delivery', 'GET');
        auth()->guard()->setUser($this->editorB);
        app()->instance('request', $reqCrossSite);
        $resCrossSiteDirect = app('router')->dispatch($reqCrossSite);
        self::assertSame(403, $resCrossSiteDirect->getStatusCode());
        self::assertSame('forbidden', json_decode((string) $resCrossSiteDirect->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertStringNotContainsString('</html>', (string) $resCrossSiteDirect->getContent());

        self::assertCount(4, $deniedLogs);
        self::assertNull($deniedLogs[0]['site']);
        self::assertSame($this->siteA->siteId, $deniedLogs[1]['site']);
        self::assertSame($this->siteA->siteId, $deniedLogs[2]['site']);
        self::assertSame($this->siteA->siteId, $deniedLogs[3]['site']);
        self::assertSame($beforeDenied, $this->dbSnapshot());

        // Authorized GET /admin/content/editor/delivery -> full admin HTML shell with Livewire assets
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $editorRes = $this->get('https://a.test/admin/content/editor/delivery?theme=agency&siteAlias=s1');
        self::assertSame(200, $editorRes->getStatusCode());
        self::assertStringContainsString('private', (string) $editorRes->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $editorRes->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $editorRes->headers->get('X-Robots-Tag'));

        $editorHtml = (string) $editorRes->getContent();
        self::assertStringContainsString('<!doctype html>', strtolower($editorHtml));
        self::assertStringContainsString('</html>', $editorHtml);
        self::assertStringContainsString('wire:snapshot', $editorHtml);
        self::assertStringContainsString('data-admin-shell="true"', $editorHtml);

        // Parse DOM with HTMLDocument (no regex!) to verify Livewire script & zero storefront scripts
        $dom = HTMLDocument::createFromString($editorHtml, LIBXML_NOERROR);
        $scripts = $dom->getElementsByTagName('script');
        self::assertGreaterThanOrEqual(1, $scripts->length, 'Admin editor HTML shell MUST include Livewire script asset');
        $livewireUpdateUri = '';
        foreach ($scripts as $script) {
            $src = (string) $script->getAttribute('src');
            $updateUri = (string) $script->getAttribute('data-update-uri');
            self::assertNotSame('', $src, 'Only Livewire external asset script is allowed in admin shell');
            self::assertStringContainsString('livewire', strtolower($src));
            self::assertSame('a.test', parse_url($updateUri, PHP_URL_HOST));
            $updatePath = (string) parse_url($updateUri, PHP_URL_PATH);
            self::assertStringStartsWith('/livewire-', $updatePath);
            self::assertStringEndsWith('/update', $updatePath);
            $livewireUpdateUri = $updateUri;
        }
        self::assertNotSame('', $livewireUpdateUri);

        // Extract wire:snapshot from mounted EditPage root <section> and execute REAL POST to Livewire update URI!
        $lwSnapshot = null;
        foreach ($dom->getElementsByTagName('section') as $section) {
            if ($section->hasAttribute('wire:snapshot')) {
                $lwSnapshot = $section->getAttribute('wire:snapshot');
                break;
            }
        }
        self::assertNotNull($lwSnapshot, 'Mounted EditPage wire:snapshot MUST be present in editor HTML shell');

        $updateUrl = $livewireUpdateUri;
        $updateRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $lwSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'setLocalField', 'params' => ['intro-2', 'heading', 'Заголовок через Livewire HTTP', 'local']],
                    ['path' => '', 'method' => 'save', 'params' => ['rev2-lw-http-d2']],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        self::assertSame(200, $updateRes->getStatusCode(), (string) $updateRes->getContent());

        // Verify committed d2 in a fresh PG connection (distinct backend PID)
        $freshRows = $this->readRowsInFreshConnection('cms_drafts', [
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'node_id' => 'delivery',
            'locale' => 'ru',
        ]);
        self::assertCount(1, $freshRows);
        self::assertSame(2, (int) $freshRows[0]['version']);
        $savedBody = json_decode((string) $freshRows[0]['document'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Заголовок через Livewire HTTP', $savedBody['slots']['main'][0]['overrides']['heading']);

        // Verify preview HTML STILL has 0 <script> tags (storefront JS remains strictly forbidden!)
        auth()->guard()->setUser($this->editorA);
        $reqIssue = Request::create(
            'https://a.test/admin/content/preview/delivery',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['version' => 'd2', 'locale' => 'ru', 'theme' => 'agency', 'siteAlias' => 's1'], JSON_THROW_ON_ERROR),
        );
        $reqIssue->cookies->add($this->previewSessionCookies('rev2-http-sess'));
        app()->instance('request', $reqIssue);
        $previewIssueRes = app('router')->dispatch($reqIssue);
        self::assertSame(200, $previewIssueRes->getStatusCode(), (string) $previewIssueRes->getContent());
        $previewToken = (string) json_decode((string) $previewIssueRes->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
        $reqPreview = Request::create('https://a.test/preview/'.$previewToken, 'GET');
        $reqPreview->cookies->add($this->previewSessionCookies('rev2-http-sess'));
        app()->instance('request', $reqPreview);
        $previewHtmlRes = app('router')->dispatch($reqPreview);
        self::assertSame(200, $previewHtmlRes->getStatusCode());
        $previewDom = HTMLDocument::createFromString((string) $previewHtmlRes->getContent(), LIBXML_NOERROR);
        self::assertSame(0, $previewDom->getElementsByTagName('script')->length, 'Preview HTML MUST contain 0 <script> tags');

        // Negative injection: replaying stale d1 snapshot via POST /livewire-{hash}/update -> HTTP 409 stale_draft + problem JSON + content.denied, no testing.ERROR, DB unchanged
        $beforeStale = $this->dbSnapshot();
        $lwDeniedLogs = [];
        $lwErrorLogs = [];
        app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$lwDeniedLogs, &$lwErrorLogs): void {
            if ($event->message === 'content.denied') {
                $lwDeniedLogs[] = $event->context;
            }
            if ($event->level === 'error' || $event->level === 'critical' || $event->level === 'emergency') {
                $lwErrorLogs[] = ['level' => $event->level, 'message' => $event->message];
            }
        });

        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $staleUpdateRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $lwSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'setLocalField', 'params' => ['intro-2', 'heading', 'Устаревшая вкладка '.self::CANARY, 'local']],
                    ['path' => '', 'method' => 'save', 'params' => ['rev2-lw-http-stale']],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        $staleUpdateRes->assertStatus(409);
        self::assertSame('application/problem+json', $staleUpdateRes->headers->get('Content-Type'));
        self::assertTrue($staleUpdateRes->headers->hasCacheControlDirective('private'));
        self::assertTrue($staleUpdateRes->headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex, nofollow', $staleUpdateRes->headers->get('X-Robots-Tag'));
        self::assertStringNotContainsString(self::CANARY, (string) $staleUpdateRes->getContent());
        $staleBody = json_decode((string) $staleUpdateRes->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('urn:flex:problem:stale-draft', $staleBody['type']);
        self::assertSame(409, $staleBody['status']);
        self::assertSame('stale_draft', $staleBody['code']);
        self::assertTrue(Str::isUuid((string) ($staleBody['requestId'] ?? '')));
        self::assertNotEmpty($lwDeniedLogs);
        $lastDenied = end($lwDeniedLogs);
        self::assertSame($this->siteA->siteId, $lastDenied['site']);
        self::assertSame(409, $lastDenied['status']);
        self::assertSame('stale_draft', $lastDenied['code']);
        self::assertSame([], $lwErrorLogs, 'Handled ContentException MUST NOT emit testing.ERROR');
        self::assertSame($beforeStale['cms_drafts'], $this->dbSnapshot()['cms_drafts']);

        // Negative injection: revoke editor role in a separate PG connection/PID -> Livewire HTTP save MUST return HTTP 403 forbidden + problem JSON + content.denied and leave DB intact
        $beforeRevoke = $this->dbSnapshot();
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        config(['database.connections.revoker' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('revoker');
        try {
            $revokerPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $revokerPid);
            app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA);
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('revoker');
        }
        $afterRevokeSnapshot = $this->dbSnapshot();
        self::assertNotSame($beforeRevoke['aut_role_assignments'], $afterRevokeSnapshot['aut_role_assignments']);

        $deniedCountBeforeRevokeCall = count($lwDeniedLogs);
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $revokedUpdateRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $lwSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'setLocalField', 'params' => ['intro-2', 'heading', 'Несанкционированная правка '.self::CANARY, 'local']],
                    ['path' => '', 'method' => 'save', 'params' => ['rev2-lw-http-revoked']],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        $revokedUpdateRes->assertStatus(403);
        self::assertSame('application/problem+json', $revokedUpdateRes->headers->get('Content-Type'));
        self::assertTrue($revokedUpdateRes->headers->hasCacheControlDirective('private'));
        self::assertTrue($revokedUpdateRes->headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex, nofollow', $revokedUpdateRes->headers->get('X-Robots-Tag'));
        self::assertStringNotContainsString(self::CANARY, (string) $revokedUpdateRes->getContent());
        $revokedBody = json_decode((string) $revokedUpdateRes->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('urn:flex:problem:forbidden', $revokedBody['type']);
        self::assertSame(403, $revokedBody['status']);
        self::assertSame('forbidden', $revokedBody['code']);
        self::assertTrue(Str::isUuid((string) ($revokedBody['requestId'] ?? '')));
        self::assertSame($deniedCountBeforeRevokeCall + 1, count($lwDeniedLogs));
        $revokedDenied = end($lwDeniedLogs);
        self::assertSame($this->siteA->siteId, $revokedDenied['site']);
        self::assertSame(403, $revokedDenied['status']);
        self::assertSame('forbidden', $revokedDenied['code']);
        self::assertSame([], $lwErrorLogs, 'Revoked-role Livewire ContentException MUST NOT emit testing.ERROR');
        self::assertSame($afterRevokeSnapshot['cms_drafts'], $this->dbSnapshot()['cms_drafts']);

        // Negative injection: unauthenticated Livewire HTTP POST on valid site -> HTTP 401 authentication_required with resolved site
        $deniedCountBeforeUnauth = count($lwDeniedLogs);
        $this->flushSession();
        auth()->guard()->forgetUser();
        $unauthUpdateRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $lwSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'save', 'params' => ['rev2-lw-http-unauth']],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        $unauthUpdateRes->assertStatus(401);
        self::assertSame('application/problem+json', $unauthUpdateRes->headers->get('Content-Type'));
        self::assertSame('authentication_required', $unauthUpdateRes->json('code'));
        self::assertSame($deniedCountBeforeUnauth + 1, count($lwDeniedLogs));
        self::assertSame($this->siteA->siteId, end($lwDeniedLogs)['site']);
        self::assertSame([], $lwErrorLogs);
        self::assertSame($afterRevokeSnapshot['cms_drafts'], $this->dbSnapshot()['cms_drafts']);
        $this->assertCleanScopeTickets();
    }

    /**
     * T09-R1-13 (rev2):
     * Full UI flow for shared section `weekly` via EditPage Livewire component (`Livewire::test(EditPage::class, ...)`):
     * - Renders `sectionValues` inputs and `wire:click="computeSectionImpact"` button in `edit-page.blade.php`.
     * - Exercises full 4/6 -> 4/8 -> 8/8 transition via UI component actions (`setSectionField`, `computeSectionImpact`,
     *   `confirmScope`, `save`), displaying all affected placements and `/delivery` exception in rendered HTML.
     * - Negative injections: `confirmScope` before `computeSectionImpact` (422), unknown section field (422),
     *   non-section node calling `setSectionField` (422), and revoked role calling `confirmScope` (403) without DB drift.
     */
    public function test_rev2_section_values_ui_compute_impact_and_confirm_scope464888(): void
    {
        $this->seedStandardNodes($this->siteA);
        $weeklyDoc = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Section,
            key: new DocumentKey($this->siteA, 'weekly', 'ru'),
            version: 0,
            baseRevision: null,
            body: new SectionBody(['limit' => 6]),
        );
        $deliveryR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $promoR2 = $this->loadFixtureDocument($this->siteA, 'promo-r2.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($weeklyDoc, $deliveryR8, $promoR2): void {
            $viewer = app(Viewer::class);
            $saver = app(SaveDraft::class);
            $saver->handle($this->siteA, $viewer, new DraftPatch('weekly', 'ru', 0, 'b1-studio-1', 'rev2-r13-seed-weekly', []), initialDocument: $weeklyDoc);
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'rev2-r13-seed-delivery', []), initialDocument: $deliveryR8);
            $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 0, 'b1-studio-1', 'rev2-r13-seed-promo', []), initialDocument: $promoR2);
        });

        // HTTP GET /admin/content/editor/weekly renders sectionValues & computeSectionImpact in admin HTML shell
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $sectionHttp = $this->get('https://a.test/admin/content/editor/weekly');
        self::assertSame(200, $sectionHttp->getStatusCode());
        $sectionHtml = (string) $sectionHttp->getContent();
        self::assertStringContainsString('</html>', $sectionHtml);
        self::assertStringContainsString('data-section-input="weekly.limit"', $sectionHtml);
        self::assertStringContainsString('wire:click="computeSectionImpact"', $sectionHtml);
        self::assertStringNotContainsString('wire:click="confirmScope"', $sectionHtml);

        $this->asStaffA(function (): void {
            // Livewire::test(EditPage::class) with loaded section `weekly` (limit=6)
            $lw = Livewire::test(EditPage::class, [
                'nodeId' => 'weekly',
                'locale' => 'ru',
            ]);
            $lw->assertSee('weekly · Черновик d1')
                ->assertSeeHtml('data-section-input="weekly.limit"')
                ->assertSeeHtml('wire:click="computeSectionImpact"')
                ->assertDontSeeHtml('wire:click="confirmScope"');

            // Negative injection 1: confirmScope before computeSectionImpact -> 422 impact_preview_required, state unchanged
            $snapBefore = $this->dbSnapshot();
            try {
                $lw->call('confirmScope');
                self::fail('Expected ContentException impact_preview_required');
            } catch (ContentException $e) {
                self::assertSame('impact_preview_required', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
            $lw->assertSet('scopeConfirmed', false)
                ->assertSet('confirmedScopePayload', null);
            self::assertSame($snapBefore, $this->dbSnapshot());

            // Negative injection 2: unknown section field -> 422 unknown_field, sectionValues unchanged
            try {
                $lw->call('setSectionField', 'nonexistent_field', 99);
                self::fail('Expected ContentException unknown_field');
            } catch (ContentException $e) {
                self::assertSame('unknown_field', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
            self::assertSame(['limit' => 6], $lw->get('form')->sectionValues);
            self::assertSame($snapBefore, $this->dbSnapshot());

            // Step 1 (4/6): UI button computeSectionImpact (0 args) computes against real PG page drafts!
            $lw->call('computeSectionImpact')
                ->assertSet('scopeConfirmed', false)
                ->assertSeeHtml('data-impact-placement="delivery:front-7"')
                ->assertSeeHtml('data-impact-placement="promo:promo-2"')
                ->assertSeeHtml('data-impact-exception="delivery:front-7"')
                ->assertSeeHtml('wire:click="confirmScope"');
            $impact46 = $lw->get('impactSummary');
            self::assertSame(['delivery' => 4, 'promo' => 6], $impact46['effectiveByPage']);
            self::assertCount(1, $impact46['exceptions']);
            self::assertSame('/delivery', $impact46['exceptions'][0]['slug']);

            // Step 2 (4/8): Edit limit from 6 -> '8' (HTML number input string), recompute impact, confirm scope, save!
            $lw->call('setSectionField', 'limit', '8')
                ->assertSet('status', 'changed')
                ->assertSet('hasUnsavedChanges', true)
                ->assertSet('impactSummary', null)
                ->assertSet('scopeConfirmed', false);
            self::assertSame(8, $lw->get('form')->sectionValues['limit']);

            // Confirming scope right after edit before recalculating MUST be rejected (stale impact blocked)!
            try {
                $lw->call('confirmScope');
                self::fail('Expected ContentException impact_preview_required after editing section value');
            } catch (ContentException $e) {
                self::assertSame('impact_preview_required', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }

            $lw->call('computeSectionImpact')
                ->assertSeeHtml('data-impact-placement="delivery:front-7"')
                ->assertSeeHtml('data-impact-placement="promo:promo-2"')
                ->assertSeeHtml('data-impact-exception="delivery:front-7"')
                ->assertSeeHtml('wire:click="confirmScope"')
                ->call('confirmScope')
                ->assertSet('scopeConfirmed', true)
                ->assertSeeHtml('data-scope-status="confirmed"');
            $payload48 = $lw->get('confirmedScopePayload');
            self::assertSame(['delivery' => 4, 'promo' => 8], $payload48['effectiveByPage']);
            self::assertCount(1, $payload48['exceptions']);
            self::assertSame('/delivery', $payload48['exceptions'][0]['slug']);
            self::assertSame(4, $payload48['exceptions'][0]['effectiveValue']);
            self::assertSame(8, $payload48['exceptions'][0]['valueAfterReset']);

            $lw->call('save', 'rev2-r13-save-weekly-d2')
                ->assertSet('status', 'accepted')
                ->assertSet('hasUnsavedChanges', false);

            $freshWeekly = $this->readRowsInFreshConnection('cms_drafts', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'weekly',
                'locale' => 'ru',
            ]);
            self::assertCount(1, $freshWeekly);
            self::assertSame(2, (int) $freshWeekly[0]['version']);
            self::assertSame(8, json_decode((string) $freshWeekly[0]['document'], true, flags: JSON_THROW_ON_ERROR)['values']['limit']);

            // Step 3 (8/8): Reset delivery's local override (front-7.limit) -> recalculate & confirm scope via Livewire UI!
            app(SaveDraft::class)->handle(
                $this->siteA,
                app(Viewer::class),
                new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'rev2-r13-reset-delivery', [
                    ['op' => 'reset_field', 'instance' => 'front-7', 'fieldId' => 'limit'],
                ]),
            );

            $lw88 = Livewire::test(EditPage::class, [
                'nodeId' => 'weekly',
                'locale' => 'ru',
            ]);
            $lw88->call('computeSectionImpact')
                ->assertSeeHtml('data-impact-placement="delivery:front-7"')
                ->assertSeeHtml('data-impact-placement="promo:promo-2"')
                ->assertDontSeeHtml('data-impact-exception=')
                ->assertSeeHtml('wire:click="confirmScope"')
                ->call('confirmScope')
                ->assertSet('scopeConfirmed', true)
                ->assertSeeHtml('data-scope-status="confirmed"');
            $payload88 = $lw88->get('confirmedScopePayload');
            self::assertSame(['delivery' => 8, 'promo' => 8], $payload88['effectiveByPage']);
            self::assertSame([], $payload88['exceptions']);

            // Negative injection 3: page node calling setSectionField / 0-arg computeSectionImpact -> 422 section_required
            $lwPage = Livewire::test(EditPage::class, ['nodeId' => 'delivery', 'locale' => 'ru']);
            try {
                $lwPage->call('setSectionField', 'limit', 8);
                self::fail('Expected ContentException section_required on page node');
            } catch (ContentException $e) {
                self::assertSame('section_required', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
            try {
                $lwPage->call('computeSectionImpact');
                self::fail('Expected ContentException section_required for 0-arg computeSectionImpact on page node');
            } catch (ContentException $e) {
                self::assertSame('section_required', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
        });

        // Negative injection 4: revoke editor role in fresh PG connection -> confirmScope denied (403)
        $lwDeny = null;
        $this->asStaffA(function () use (&$lwDeny): void {
            $lwDeny = Livewire::test(EditPage::class, ['nodeId' => 'weekly', 'locale' => 'ru'])
                ->call('computeSectionImpact');
        });
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        config(['database.connections.revoker' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('revoker');
        try {
            $revokerPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $revokerPid);
            app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA);
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('revoker');
        }

        $snapAfterRevoke = $this->dbSnapshot();
        $this->asStaffA(function () use ($lwDeny): void {
            try {
                $lwDeny->call('confirmScope');
                self::fail('Expected ContentException forbidden after role revocation');
            } catch (ContentException $e) {
                self::assertSame('forbidden', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }
            $lwDeny->assertSet('scopeConfirmed', false)
                ->assertSet('confirmedScopePayload', null);
        });
        self::assertSame($snapAfterRevoke['cms_drafts'], $this->dbSnapshot()['cms_drafts']);
        $this->assertCleanScopeTickets();
    }

    /**
     * T09-V2-R1-02 (P, N, J3):
     * Tab A computes shared-section impact for `weekly.limit 6 -> 8` (`/delivery`, `/promo`).
     * Tab B discards the `promo` draft in PostgreSQL before Tab A confirms.
     * Tab A calls `confirmScope()` -> MUST re-read live DB dependencies, refuse stale scope with
     * 409 `impact_changed` (and HTTP 409 + problem JSON + `content.denied` over Livewire HTTP),
     * leave `scopeConfirmed === false`, and refresh `impactSummary` without `/promo`.
     */
    public function test_rev2_confirm_scope_detects_dependency_drift_and_returns409_impact_changed(): void
    {
        $this->seedStandardNodes($this->siteA);
        $weeklyDoc = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Section,
            key: new DocumentKey($this->siteA, 'weekly', 'ru'),
            version: 0,
            baseRevision: null,
            body: new SectionBody(['limit' => 6]),
        );
        $deliveryR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $promoR2 = $this->loadFixtureDocument($this->siteA, 'promo-r2.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($weeklyDoc, $deliveryR8, $promoR2): void {
            $viewer = app(Viewer::class);
            $saver = app(SaveDraft::class);
            $saver->handle($this->siteA, $viewer, new DraftPatch('weekly', 'ru', 0, 'b1-studio-1', 'r2-impact-seed-weekly', []), initialDocument: $weeklyDoc);
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r2-impact-seed-delivery', []), initialDocument: $deliveryR8);
            $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 0, 'b1-studio-1', 'r2-impact-seed-promo', []), initialDocument: $promoR2);
        });

        // 1. Open Tab A via HTTP admin shell and compute impact (weekly.limit 6 -> 8) via real Livewire HTTP update
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $editorRes = $this->get('https://a.test/admin/content/editor/weekly');
        self::assertSame(200, $editorRes->getStatusCode());
        $dom = HTMLDocument::createFromString((string) $editorRes->getContent(), LIBXML_NOERROR);
        $updateUrl = '';
        foreach ($dom->getElementsByTagName('script') as $script) {
            if ($script->hasAttribute('data-update-uri')) {
                $updateUrl = (string) $script->getAttribute('data-update-uri');
                break;
            }
        }
        self::assertNotSame('', $updateUrl);
        $initialSnapshot = null;
        foreach ($dom->getElementsByTagName('section') as $section) {
            if ($section->hasAttribute('wire:snapshot')) {
                $initialSnapshot = $section->getAttribute('wire:snapshot');
                break;
            }
        }
        self::assertNotNull($initialSnapshot);

        $computeRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $initialSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'setSectionField', 'params' => ['limit', '8']],
                    ['path' => '', 'method' => 'computeSectionImpact', 'params' => []],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        self::assertSame(200, $computeRes->getStatusCode(), (string) $computeRes->getContent());
        $computedSnapshot = (string) $computeRes->json('components.0.snapshot');
        self::assertNotSame('', $computedSnapshot);
        $computedData = json_decode($computedSnapshot, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['/delivery', '/promo'], $computedData['data']['impactSummary'][0]['connectedPages'][0]);

        // Also prepare a direct Tab A EditPage instance that computed the same 6 -> 8 impact before Tab B acts
        $tabA = new EditPage;
        $this->asStaffA(function () use ($tabA): void {
            $tabA->mount('weekly', 'ru');
            $tabA->setSectionField('limit', 8);
            $summaryBefore = $tabA->computeSectionImpact();
            self::assertSame(['/delivery', '/promo'], $summaryBefore['connectedPages']);
            self::assertSame(['/promo'], $summaryBefore['changedPages']);
            self::assertSame(['delivery' => 4, 'promo' => 8], $summaryBefore['effectiveByPage']);
            self::assertFalse($tabA->scopeConfirmed);
        });

        // 2. Tab B discards draft `promo` in PostgreSQL (verified in fresh PG connection/PID!)
        $this->asStaffA(function (): void {
            app(SaveDraft::class)->discardDraft(
                $this->siteA,
                app(Viewer::class),
                new DocumentKey($this->siteA, 'promo', 'ru'),
                expectedVersion: 1,
                operationKey: 'r2-tab-b-discard-promo',
            );
        });
        $freshPromo = $this->readRowsInFreshConnection('cms_drafts', [
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'node_id' => 'promo',
            'locale' => 'ru',
        ]);
        self::assertCount(1, $freshPromo);
        self::assertTrue(json_decode((string) $freshPromo[0]['document'], true, flags: JSON_THROW_ON_ERROR)['discarded'] ?? false);

        // 3. Direct Tab A calls confirmScope() -> MUST fail with 409 impact_changed, scopeConfirmed === false, refreshed impactSummary without /promo!
        $snapBeforeConfirm = $this->dbSnapshot();
        $this->asStaffA(function () use ($tabA): void {
            try {
                $tabA->confirmScope();
                self::fail('Expected ContentException 409 impact_changed after Tab B discarded promo');
            } catch (ContentException $e) {
                self::assertSame('impact_changed', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
            self::assertFalse($tabA->scopeConfirmed);
            self::assertNull($tabA->confirmedScopePayload);
            self::assertNotNull($tabA->impactSummary);
            self::assertSame(['/delivery'], $tabA->impactSummary['connectedPages']);
            self::assertSame([], $tabA->impactSummary['changedPages']);
            self::assertSame(['delivery' => 4], $tabA->impactSummary['effectiveByPage']);
            self::assertSame(['delivery:front-7' => 4], $tabA->impactSummary['effectiveByPlacement']);
            self::assertCount(1, $tabA->impactSummary['affectedPlacements']);
            self::assertSame('delivery', $tabA->impactSummary['affectedPlacements'][0]['nodeId']);
        });
        self::assertSame($snapBeforeConfirm, $this->dbSnapshot());

        // 4. Livewire HTTP Tab A calls confirmScope() with stale snapshot -> HTTP 409 + problem JSON + content.denied, zero testing.ERROR, DB unchanged!
        $deniedLogs = [];
        $errorLogs = [];
        app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$deniedLogs, &$errorLogs): void {
            if ($event->message === 'content.denied') {
                $deniedLogs[] = $event->context;
            }
            if ($event->level === 'error' || $event->level === 'critical' || $event->level === 'emergency') {
                $errorLogs[] = ['level' => $event->level, 'message' => $event->message];
            }
        });

        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $httpConfirmRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $computedSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'confirmScope', 'params' => []],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        $httpConfirmRes->assertStatus(409);
        self::assertSame('application/problem+json', $httpConfirmRes->headers->get('Content-Type'));
        self::assertTrue($httpConfirmRes->headers->hasCacheControlDirective('private'));
        self::assertTrue($httpConfirmRes->headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex, nofollow', $httpConfirmRes->headers->get('X-Robots-Tag'));
        $problem = json_decode((string) $httpConfirmRes->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('urn:flex:problem:impact-changed', $problem['type']);
        self::assertSame(409, $problem['status']);
        self::assertSame('impact_changed', $problem['code']);
        self::assertTrue(Str::isUuid((string) ($problem['requestId'] ?? '')));
        self::assertCount(1, $deniedLogs);
        self::assertSame($this->siteA->siteId, $deniedLogs[0]['site']);
        self::assertSame(409, $deniedLogs[0]['status']);
        self::assertSame('impact_changed', $deniedLogs[0]['code']);
        self::assertSame([], $errorLogs);
        self::assertSame($snapBeforeConfirm, $this->dbSnapshot());

        // 5. After reviewing the refreshed impactSummary (without /promo), Tab A confirms scope cleanly!
        $this->asStaffA(function () use ($tabA): void {
            $tabA->confirmScope();
            self::assertTrue($tabA->scopeConfirmed);
            self::assertSame(['/delivery'], $tabA->confirmedScopePayload['connectedPages']);
            self::assertSame(['delivery' => 4], $tabA->confirmedScopePayload['effectiveByPage']);
        });

        // 6. Negative probe: revoked role on stale impact snapshot MUST return 403 forbidden BEFORE recalculating impact!
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        config(['database.connections.revoker' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('revoker');
        try {
            $revokerPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $revokerPid);
            app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA);
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::purge('revoker');
        }
        $snapAfterRevoke = $this->dbSnapshot();
        $this->withSession([auth()->guard()->getName() => $this->editorA->getAuthIdentifier()]);
        $revokedConfirmRes = $this->postJson($updateUrl, [
            'components' => [[
                'snapshot' => $computedSnapshot,
                'updates' => [],
                'calls' => [
                    ['path' => '', 'method' => 'confirmScope', 'params' => []],
                ],
            ]],
        ], ['X-Livewire' => 'true']);
        $revokedConfirmRes->assertStatus(403);
        self::assertSame('forbidden', $revokedConfirmRes->json('code'));
        self::assertSame($this->siteA->siteId, end($deniedLogs)['site']);
        self::assertSame([], $errorLogs);
        self::assertSame($snapAfterRevoke['cms_drafts'], $this->dbSnapshot()['cms_drafts']);
        $this->assertCleanScopeTickets();
    }
}
