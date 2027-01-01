<?php

declare(strict_types=1);

namespace Flex\Bench;

use DateTimeImmutable;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Data\RouteContributions;
use Flex\Publication\Data\RouteEntry;
use Flex\Publication\Data\RouteMap;
use Flex\Publication\Routes\CompileRoutes;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use Tenant\Enums\IsolationMode;
use UnexpectedValueException;

#[BeforeMethods('setUp')]
final class CompileRoutesBench
{
    private ?CompileRoutes $compiler = null;

    private ?ExecutionContext $scope = null;

    /** @var array<string, array<string, Revision>> */
    private array $candidateNodes = [];

    private ?RouteContributions $contributions = null;

    private ?RouteMap $routes = null;

    /** @var array{normalized: string, redirectNeeded: bool, rawPath: string}|null */
    private ?array $path = null;

    public function setUp(): void
    {
        $this->compiler = new CompileRoutes;
        $this->scope = new ExecutionContext(
            installationId: 'inst-bench',
            tenantId: 'acc-bench',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-bench', 'site', 's1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: ExecutionContext::defaultAppIdForInstallation('inst-bench'),
        );

        $now = new DateTimeImmutable('2026-12-26T12:00:00Z');
        $slugs = [
            'home' => 'home',
            'about' => 'o-kompanii',
            'services' => 'uslugi',
            'contacts' => 'kontakty',
            'blog' => 'blog',
            'faq' => 'voprosy',
            'terms' => 'usloviya',
            'privacy' => 'politika',
            'pricing' => 'tseny',
            'cases' => 'keisy',
            'team' => 'komanda',
            'careers' => 'karera',
        ];

        $previousRoutes = [];
        foreach ($slugs as $nodeId => $ruSlug) {
            $parentId = in_array($nodeId, ['team', 'careers'], true) ? 'about' : null;
            $this->candidateNodes[$nodeId]['ru'] = new Revision(
                key: new RevisionKey(new DocumentKey($this->scope(), $nodeId, 'ru'), 2),
                format: 1,
                schemaVersion: 1,
                kind: NodeKind::Page,
                body: new PageBody(
                    parentId: $parentId,
                    slug: $ruSlug,
                    seo: ['title' => "RU {$nodeId}", 'index' => $nodeId !== 'terms'],
                    slots: [],
                ),
                authorId: 'u1',
                source: 'bench',
                documentHash: hash('sha256', "{$nodeId}:ru"),
                createdAt: $now,
            );
            $this->candidateNodes[$nodeId]['en'] = new Revision(
                key: new RevisionKey(new DocumentKey($this->scope(), $nodeId, 'en'), 2),
                format: 1,
                schemaVersion: 1,
                kind: NodeKind::Page,
                body: new PageBody(
                    parentId: $parentId,
                    slug: $nodeId,
                    seo: ['title' => "EN {$nodeId}", 'index' => $nodeId !== 'terms'],
                    slots: [],
                ),
                authorId: 'u1',
                source: 'bench',
                documentHash: hash('sha256', "{$nodeId}:en"),
                createdAt: $now,
            );

            if ($nodeId === 'pricing') {
                $previousRoutes[] = new RouteEntry(
                    siteId: 's1',
                    locale: 'ru',
                    normalizedPath: '/old-tseny',
                    owner: 'cms.content',
                    target: 'pricing',
                    kind: 'canonical',
                    indexable: true,
                    releaseNo: 1,
                );
            }
            if ($nodeId === 'cases') {
                $previousRoutes[] = new RouteEntry(
                    siteId: 's1',
                    locale: 'en',
                    normalizedPath: '/en/portfolio',
                    owner: 'cms.content',
                    target: 'cases',
                    kind: 'canonical',
                    indexable: true,
                    releaseNo: 1,
                );
            }
        }

        $previousRoutes[] = new RouteEntry(
            siteId: 's1',
            locale: 'ru',
            normalizedPath: '/catalog/widget-1',
            owner: 'store.catalog',
            target: 'widget-1',
            kind: 'canonical',
            indexable: true,
            releaseNo: 1,
        );

        $this->contributions = new RouteContributions(
            canonicalDomain: 'example.test',
            reservedSubtrees: ['/catalog'],
            goneEntries: [
                ['path' => '/deprecated-promo', 'locale' => 'ru', 'owner' => 'cms.content', 'target' => 'promo-1'],
            ],
            previousRoutes: $previousRoutes,
            supportedLocales: ['ru', 'en'],
            releaseNo: 2,
        );
    }

    #[Revs(50)]
    #[Iterations(5)]
    #[AfterMethods('checkRoutes')]
    public function benchCompileRoutes(): void
    {
        $this->routes = $this->compiler()->handle($this->scope(), $this->candidateNodes, $this->contributions());
    }

    public function checkRoutes(): void
    {
        $routes = $this->routes ?? throw new UnexpectedValueException('Missing compiled route map.');
        $entries = array_column($routes->entries, null, 'normalizedPath');
        if (count($entries) !== 28 || count($routes->sitemap) !== 23
            || ($entries['/o-kompanii/komanda']->target ?? null) !== 'team'
            || ($entries['/en/about/careers']->target ?? null) !== 'careers'
            || ($entries['/old-tseny']->kind ?? null) !== 'redirect'
            || ($entries['/en/portfolio']->kind ?? null) !== 'redirect'
            || ($entries['/deprecated-promo']->kind ?? null) !== 'gone'
            || ($entries['/catalog/widget-1']->releaseNo ?? null) !== 2) {
            throw new UnexpectedValueException('Expected bilingual routes, redirects, gone and retained catalog entries.');
        }
    }

    #[Revs(200)]
    #[Iterations(5)]
    #[AfterMethods('checkPath')]
    public function benchNormalizeRequestPath(): void
    {
        $this->path = CompileRoutes::normalizeRequestPath('/en/cafe%CC%81/%D0%BA%D0%BE%D0%BC%D0%BF%D0%B0%D0%BD%D0%B8%D1%8F/');
    }

    public function checkPath(): void
    {
        if ($this->path === null || $this->path['normalized'] !== '/en/café/компания' || ! $this->path['redirectNeeded']) {
            throw new UnexpectedValueException('Expected redirect to the NFC path without a trailing slash.');
        }
    }

    private function compiler(): CompileRoutes
    {
        return $this->compiler ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function contributions(): RouteContributions
    {
        return $this->contributions ?? throw new \LogicException('Benchmark not initialized.');
    }
}
