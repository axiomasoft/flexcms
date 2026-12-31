<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Flex\Publication\Cache\CachePolicyRegistry;
use Flex\Publication\Contracts\PageCacheClassifier;
use Flex\Publication\Data\PageView;
use Flex\Publication\Data\RenderedPageResponse;
use Flex\Publication\Enums\CacheEnvelope;
use PHPUnit\Framework\TestCase;

final class RenderedPageResponseAndCachePolicyTest extends TestCase
{
    public function test_cache_policy_registry_supports_default_rules_and_third_party_extensions(): void
    {
        $registry = CachePolicyRegistry::defaults();

        $staticView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'core.hero', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::ReleaseSnapshot, $registry->classify($staticView, '<section>Hero</section>'));

        $formsView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'forms.contact', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::Interactive, $registry->classify($formsView, '<form></form>'));

        $storeView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'store.catalog', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::LiveTagged, $registry->classify($storeView, '<div>Catalog</div>'));

        // Custom extension prefixes and classifiers plug in without modifying packages/publication.
        $registry->registerInteractivePrefix('crm.');
        $crmView = new PageView(status: 200, code: 'ok', headers: [], generation: 1, blocks: [['type' => 'crm.quote', 'status' => 'ok']]);
        self::assertSame(CacheEnvelope::Interactive, $registry->classify($crmView, '<div>Quote</div>'));

        $registry->addClassifier(new class implements PageCacheClassifier
        {
            public function classify(PageView $view, string $fragmentsHtml): ?CacheEnvelope
            {
                return str_contains($fragmentsHtml, 'data-custom-live') ? CacheEnvelope::LiveTagged : null;
            }
        });
        self::assertSame(CacheEnvelope::LiveTagged, $registry->classify($staticView, '<div data-custom-live>1</div>'));
    }

    public function test_rendered_page_response_round_trips_and_handles_etag_304(): void
    {
        $raw = [
            'status' => 200,
            'code' => 'ok',
            'headers' => ['ETag' => 'W/"1-abc"', 'Cache-Control' => 'public, max-age=60'],
            'etag' => 'W/"1-abc"',
            'cacheable' => true,
            'cacheEnvelope' => 'release_snapshot',
            'generation' => 1,
            'generationLabel' => 'r1',
            'manifestHash' => 'h1',
            'nodeId' => 'n1',
            'locale' => 'ru',
            'revision' => 2,
            'revisionLabel' => 'v2',
            'canonical' => 'https://example.test/',
            'seo' => ['title' => 'Home'],
            'menu' => [],
            'globals' => [],
            'release' => 'b1',
            'theme' => 'agency',
            'assets' => ['styles' => [], 'scripts' => []],
            'pinnedManifestAssets' => [],
            'blocks' => [],
            'fragmentsHtml' => '<main>Hi</main>',
            'html' => '<!doctype html><main>Hi</main>',
            'cacheKey' => null,
            'cacheHit' => false,
        ];

        $dto = RenderedPageResponse::fromArray($raw);
        self::assertSame(CacheEnvelope::ReleaseSnapshot, $dto->cacheEnvelope);
        self::assertSame($raw, $dto->toArray());

        $okResp = $dto->toHttpResponse('W/"other"');
        self::assertSame(200, $okResp->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $okResp->headers->get('Content-Type'));
        self::assertSame('<!doctype html><main>Hi</main>', $okResp->getContent());

        $notModified = $dto->toHttpResponse('W/"1-abc"');
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame('', $notModified->getContent());
    }
}
