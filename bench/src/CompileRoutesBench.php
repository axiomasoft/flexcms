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
use Flex\Publication\Routes\CompileRoutes;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use Tenant\Enums\IsolationMode;

#[BeforeMethods('setUp')]
final class CompileRoutesBench
{
    private ?CompileRoutes $compiler = null;

    private ?ExecutionContext $scope = null;

    /** @var array<string, array<string, Revision>> */
    private array $candidateNodes = [];

    private ?RouteContributions $contributions = null;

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
                    generation: 1,
                    normalizedPath: '/old-tseny',
                    owner: 'cms.content',
                    target: 'pricing',
                    kind: 'canonical',
                    indexable: true,
                );
            }
            if ($nodeId === 'cases') {
                $previousRoutes[] = new RouteEntry(
                    siteId: 's1',
                    locale: 'en',
                    generation: 1,
                    normalizedPath: '/en/portfolio',
                    owner: 'cms.content',
                    target: 'cases',
                    kind: 'canonical',
                    indexable: true,
                );
            }
        }

        $previousRoutes[] = new RouteEntry(
            siteId: 's1',
            locale: 'ru',
            generation: 1,
            normalizedPath: '/catalog/widget-1',
            owner: 'store.catalog',
            target: 'widget-1',
            kind: 'canonical',
            indexable: true,
        );

        $this->contributions = new RouteContributions(
            generation: 2,
            canonicalDomain: 'example.test',
            reservedSubtrees: ['/catalog'],
            goneEntries: [
                ['path' => '/deprecated-promo', 'locale' => 'ru', 'owner' => 'cms.content', 'target' => 'promo-1'],
            ],
            previousRoutes: $previousRoutes,
            supportedLocales: ['ru', 'en'],
        );
    }

    #[Revs(50)]
    #[Iterations(5)]
    public function benchCompileRoutes(): void
    {
        $this->compiler()->handle($this->scope(), $this->candidateNodes, $this->contributions());
    }

    #[Revs(200)]
    #[Iterations(5)]
    public function benchNormalizeRequestPath(): void
    {
        CompileRoutes::normalizeRequestPath('/en/cafe%CC%81/%D0%BA%D0%BE%D0%BC%D0%BF%D0%B0%D0%BD%D0%B8%D1%8F/');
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
