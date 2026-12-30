<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use DateTimeImmutable;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Filament\BlockInspector;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Scheduling\Contracts\WakeupScheduler;
use FlexCMS\Foundation\Scheduling\Data\CancelResult;
use FlexCMS\Foundation\Scheduling\Data\ScheduleResult;
use FlexCMS\Foundation\Scheduling\Data\WakeupIdentity;
use FlexCMS\Foundation\Scheduling\Data\WakeupRequest;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Contracts\SitemapUrlContributor;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Data\ReleaseRef;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Enums\CacheEnvelope;
use FlexCMS\Publication\Filament\ImpactPreviewSlideOver;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Scheduling\ScheduledReleaseHandler;
use FlexCMS\Publication\Scheduling\ScheduledReleasePlanner;
use FlexCMS\Publication\Search\PublishedPageSearchProjector;
use FlexCMS\Publication\Search\PublishedPageSearchService;
use FlexCMS\Publication\Seo\SeoGraphBuilder;
use FlexCMS\Publication\Seo\SitemapGenerator;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\SourceMapCollector;
use FlexCMS\Render\RenderMode;
use FlexCMS\Search\Data\ScopedSearchDocument;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tenant\Enums\IsolationMode;

final class ModernCmsCapabilitiesTest extends TestCase
{
    public function test_seo_graph_builder_generates_deterministic_schema_org_graph_with_breadcrumbs_and_faq(): void
    {
        $builder = new SeoGraphBuilder;
        $graph = $builder->build(
            canonicalUrl: 'https://example.com/guides/flexcms-architecture',
            locale: 'en',
            title: 'FlexCMS Architecture Guide',
            description: 'How FlexCMS delivers stateless SSR and atomic releases.',
            seo: [
                'ogImage' => 'https://example.com/media/p/cover.webp',
            ],
            blocks: [
                [
                    'type' => 'core.faq-accordion',
                    'data' => [
                        'items' => [
                            ['question' => 'Does FlexCMS run DDL in web requests?', 'answer' => 'Never.'],
                            ['question' => 'Is AI MCP opt-in?', 'answer' => 'Yes, via #[McpExposure].'],
                        ],
                    ],
                ],
            ],
            globals: [
                'site_header' => [
                    'handle' => 'site_header',
                    'values' => [
                        'siteName' => 'FlexCMS Platform',
                        'logoUrl' => 'https://example.com/media/p/logo.png',
                    ],
                ],
            ],
        );

        self::assertSame('https://schema.org', $graph['@context']);
        $nodes = $graph['@graph'];
        self::assertIsArray($nodes);
        $types = array_map(static fn (array $n): string => is_string($n['@type'] ?? null) ? $n['@type'] : '', $nodes);

        self::assertContains('Organization', $types);
        self::assertContains('WebSite', $types);
        self::assertContains('WebPage', $types);
        self::assertContains('BreadcrumbList', $types);
        self::assertContains('FAQPage', $types);

        $encoded = $builder->encode($graph);
        self::assertStringNotContainsString('</script>', $encoded);
        self::assertStringContainsString('FlexCMS Platform', $encoded);
        self::assertStringContainsString('Does FlexCMS run DDL in web requests?', $encoded);
    }

    public function test_cache_envelope_classifies_static_live_tagged_and_interactive_pages_strictly(): void
    {
        $staticView = $this->makePageView(blocks: [['type' => 'core.hero', 'status' => 'ok', 'data' => ['heading' => 'Hi']]]);
        self::assertSame(CacheEnvelope::ReleaseSnapshot, ReadPublishedPage::classifyCacheEnvelope($staticView, '<section>Hi</section>'));
        self::assertTrue(ReadPublishedPage::isPubliclyCacheable($staticView, '<section>Hi</section>'));

        $catalogView = $this->makePageView(blocks: [['type' => 'store.catalog-grid', 'status' => 'ok', 'dynamic' => true, 'data' => []]]);
        self::assertSame(CacheEnvelope::LiveTagged, ReadPublishedPage::classifyCacheEnvelope($catalogView, '<section data-dynamic="1"></section>'));
        self::assertFalse(ReadPublishedPage::isPubliclyCacheable($catalogView, '<section data-dynamic="1"></section>'));

        $formView = $this->makePageView(blocks: [['type' => 'forms.contact', 'status' => 'ok', 'data' => []]]);
        self::assertSame(CacheEnvelope::Interactive, ReadPublishedPage::classifyCacheEnvelope($formView, '<form><input name="_token" value="x"></form>'));
        self::assertFalse(ReadPublishedPage::isPubliclyCacheable($formView, '<form><input name="_token" value="x"></form>'));

        $revocableView = $this->makePageView(blocks: [['type' => 'core.image', 'status' => 'ok', 'revocable' => true, 'data' => []]]);
        self::assertSame(CacheEnvelope::Interactive, ReadPublishedPage::classifyCacheEnvelope($revocableView, '<figure></figure>'));
    }

    public function test_source_map_collector_is_strictly_zero_bytes_in_public_mode_and_annotated_in_preview(): void
    {
        $rawHtml = '<section class="fcms-hero"><h1>Hello</h1></section>';

        $publicHtml = SourceMapCollector::annotateHtml($rawHtml, RenderMode::Public, 'core.hero', 'hero-1', 'base', 'default');
        self::assertSame($rawHtml, $publicHtml);
        self::assertSame(strlen($rawHtml), strlen($publicHtml));

        $previewHtml = SourceMapCollector::annotateHtml($rawHtml, RenderMode::Preview, 'core.hero', 'hero-1', 'theme', 'default');
        self::assertStringContainsString('data-fx-block="core.hero"', $previewHtml);
        self::assertStringContainsString('data-fx-instance="hero-1"', $previewHtml);
        self::assertStringContainsString('data-fx-layer="theme"', $previewHtml);
        self::assertStringContainsString('data-fx-variant="default"', $previewHtml);

        $viewObj = new stdClass;
        $viewObj->heading = 'Hello';
        $viewObj->subtitle = 'World';
        $entry = SourceMapCollector::entry(new BlockPresentation('hero-1', 'core.hero', 'default', 'main', $viewObj), 'theme', 'default');
        self::assertSame(['heading', 'subtitle'], $entry['fields']);
    }

    public function test_in_memory_search_enforces_site_locale_visibility_isolation_and_title_ranking(): void
    {
        $service = new PublishedPageSearchService(
            new PublishedPageSearchProjector($this->makeReleaseStub([]), self::createStub(DocumentRepository::class)),
        );

        $docs = [
            new ScopedSearchDocument('p1:en', 'site-a', 'en', 'public', [
                'nodeId' => 'p1',
                'path' => '/docs/atomic-releases',
                'title' => 'Atomic Releases',
                'description' => 'Zero-downtime publishing',
                'body' => 'Immutable release pointers.',
            ]),
            new ScopedSearchDocument('p2:en', 'site-a', 'en', 'public', [
                'nodeId' => 'p2',
                'path' => '/blog/overview',
                'title' => 'Platform Overview',
                'description' => 'About FlexCMS',
                'body' => 'Supports atomic releases and blocks.',
            ]),
            new ScopedSearchDocument('p3:en', 'site-b', 'en', 'public', [
                'nodeId' => 'p3',
                'path' => '/secret',
                'title' => 'Atomic Releases on Other Site',
                'description' => '',
                'body' => '',
            ]),
            new ScopedSearchDocument('p4:en', 'site-a', 'en', 'internal', [
                'nodeId' => 'p4',
                'path' => '/internal',
                'title' => 'Atomic Releases Internal',
                'description' => '',
                'body' => '',
            ]),
        ];

        $hits = $service->searchDocuments($docs, 'atomic releases', 'site-a', 'en');
        self::assertCount(2, $hits);
        self::assertSame('p1', $hits[0]['nodeId']);
        self::assertSame('p2', $hits[1]['nodeId']);
        self::assertGreaterThan($hits[1]['rank'], $hits[0]['rank']);
    }

    public function test_sitemap_generator_emits_lastmod_alternates_and_contributed_urls(): void
    {
        $routes = [
            ['kind' => 'canonical', 'indexable' => true, 'normalized_path' => '/', 'owner' => 'cms.content', 'target' => 'home', 'locale' => 'en', 'updated_at' => '2026-12-30'],
            ['kind' => 'canonical', 'indexable' => true, 'normalized_path' => '/ru', 'owner' => 'cms.content', 'target' => 'home', 'locale' => 'ru', 'updated_at' => '2026-12-30'],
        ];
        $contributor = new class implements SitemapUrlContributor
        {
            public function contribute(object $scope, Manifest $manifest): array
            {
                return [
                    ['path' => '/shop/widget-1', 'locale' => 'en', 'lastmod' => '2026-12-29', 'changefreq' => 'daily', 'priority' => '0.8', 'targetKey' => 'store|w1'],
                ];
            }
        };

        $xml = (new SitemapGenerator($this->makeReleaseStub($routes), [$contributor]))->generate($this->makeExecutionContext());

        self::assertStringContainsString('<loc>https://example.test/</loc>', $xml);
        self::assertStringContainsString('<lastmod>2026-12-30</lastmod>', $xml);
        self::assertStringContainsString('hreflang="ru"', $xml);
        self::assertStringContainsString('<loc>https://example.test/shop/widget-1</loc>', $xml);
        self::assertStringContainsString('<changefreq>daily</changefreq>', $xml);
        self::assertStringContainsString('<priority>0.8</priority>', $xml);
    }

    public function test_scheduled_release_planner_normalizes_utc_and_emits_typed_wakeup_requests(): void
    {
        $captured = [];
        $scheduler = new class($captured) implements WakeupScheduler
        {
            /** @param list<WakeupRequest> $captured */
            public function __construct(private array &$captured) {}

            public function schedule(WakeupRequest $request): ScheduleResult
            {
                $this->captured[] = $request;

                return new ScheduleResult(status: 'created', requestKey: $request->requestKey, id: 'wakeup-1');
            }

            public function cancel(DataScope $scope, WakeupIdentity $identity): CancelResult
            {
                return new CancelResult(status: 'cancelled');
            }
        };

        $ctx = $this->makeExecutionContext();
        $dataScope = new DataScope(
            deploymentId: $ctx->installationId,
            accountId: $ctx->tenantId,
            workspaceId: $ctx->scope->scopeId,
            bindingId: 'b1',
            bindingGeneration: 1,
            accountIncarnation: '1',
            restoreEpoch: $ctx->restoreEpoch,
            principalKind: 'user',
            principalId: '01950000-0000-7000-8000-000000000010',
        );

        $planner = new ScheduledReleasePlanner($scheduler);
        $localTime = new DateTimeImmutable('2026-12-31T15:00:00+03:00');

        $pubRes = $planner->schedulePublish($ctx, $dataScope, $localTime, '01950000-0000-7000-8000-000000000010', 'agency', 'b1', 'doc-1');
        $unpubRes = $planner->scheduleUnpublish($ctx, $dataScope, 'doc-1', $localTime->modify('+2 hours'), '01950000-0000-7000-8000-000000000010');

        self::assertSame('created', $pubRes->status);
        self::assertSame('created', $unpubRes->status);
        self::assertCount(2, $captured);
        self::assertSame(ScheduledReleaseHandler::KIND_PUBLISH, $captured[0]->kind);
        self::assertSame(0, $captured[0]->fireAt->getOffset());
        self::assertSame('2026-12-31T12:00:00+00:00', $captured[0]->fireAt->format(DATE_ATOM));
        self::assertSame(ScheduledReleaseHandler::KIND_UNPUBLISH, $captured[1]->kind);
        self::assertCount(2, ScheduledReleaseHandler::definitions());
    }

    public function test_impact_preview_and_block_inspector_four_layer_ladder(): void
    {
        $summary = ImpactPreviewSlideOver::summarize(
            ['home' => ['en' => 1], 'legacy' => ['en' => 2], 'about' => ['en' => 1]],
            ['home' => ['en' => 2], 'pricing' => ['en' => 1], 'about' => ['en' => 1]],
        );
        self::assertSame(['added' => 1, 'updated' => 1, 'removed' => 1, 'unchanged' => 1, 'pendingCount' => 3], $summary);

        $inspector = new BlockInspector;
        $inspector->codeDefaults = ['heading' => 'Code Heading'];
        $inspector->themeValues = ['heading' => 'Theme Heading'];
        $inspector->sectionValues = ['heading' => 'Section Heading'];
        $inspector->localOverrides = ['heading' => 'Local Heading'];

        $ladder = $inspector->layerLadder('heading');
        self::assertSame('local', $ladder['source']);
        self::assertSame('Local Heading', $ladder['effective']);
        self::assertTrue($ladder['hasLocalOverride']);

        $op = $inspector->resetOverride('heading');
        self::assertSame(['op' => 'reset', 'fieldId' => 'heading'], $op);
        $afterReset = $inspector->layerLadder('heading');
        self::assertSame('section', $afterReset['source']);
        self::assertSame('Section Heading', $afterReset['effective']);
        self::assertFalse($afterReset['hasLocalOverride']);
    }

    /** @param list<array<string, mixed>> $blocks */
    private function makePageView(array $blocks): PageView
    {
        return new PageView(
            status: 200,
            code: 'ok',
            headers: [],
            generation: 1,
            generationLabel: 'g1',
            manifestHash: str_repeat('b', 64),
            nodeId: 'home',
            locale: 'en',
            revision: 1,
            revisionLabel: 'home/r1',
            location: null,
            canonical: 'https://example.test/',
            seo: ['title' => 'Home'],
            menu: [],
            release: 'b1',
            theme: 'agency',
            blocks: $blocks,
            presentations: [],
        );
    }

    private function makeExecutionContext(): ExecutionContext
    {
        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000002',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000002', 'site', '01950000-0000-7000-8000-000000000003'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    /** @param list<array<string, mixed>> $routes */
    private function makeReleaseStub(array $routes): ReleaseRepository
    {
        $ctx = $this->makeExecutionContext();
        $manifest = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'b1',
            theme: 'agency',
            documents: ['home' => ['en' => 1]],
            routes: [new RouteEntry(
                siteId: $ctx->scope->scopeId,
                locale: 'en',
                normalizedPath: '/',
                owner: 'cms.content',
                target: 'home',
                kind: 'canonical',
                indexable: true,
                releaseNo: 1,
            )],
            canonicalDomain: 'example.test',
        );

        $stub = self::createStub(ReleaseRepository::class);
        $stub->method('head')->willReturn(new ReleaseRef($ctx->installationId, $ctx->scope->scopeId, 1));
        $stub->method('load')->willReturn($manifest);
        $stub->method('listRoutesForRelease')->willReturn($routes);

        return $stub;
    }
}
