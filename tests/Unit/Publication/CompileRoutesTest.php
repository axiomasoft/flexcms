<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use CoreX\Context\Data\PhysicalBinding;
use DateTimeImmutable;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Publication\Data\RouteContribution;
use FlexCMS\Publication\Data\RouteContributions;
use FlexCMS\Publication\Data\RouteEntry;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Sites\SiteScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CompileRoutes::class)]
final class CompileRoutesTest extends TestCase
{
    private ?SiteScope $scope = null;

    protected function setUp(): void
    {
        $this->scope = new SiteScope(
            'inst-1',
            'acc-1',
            null,
            'site-1',
            'ru',
            new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64)),
            1,
        );
    }

    public function test_normalizes_cms_segments_and_request_paths(): void
    {
        self::assertSame('about-us', CompileRoutes::normalizeCmsSegment('about-us'));
        self::assertSame('О-нас', CompileRoutes::normalizeCmsSegment('О-нас'));
        self::assertSame('/about', CompileRoutes::normalizeRequestPath('/about/')['normalized']);
        self::assertTrue(CompileRoutes::normalizeRequestPath('/about/')['redirectNeeded']);
        self::assertFalse(CompileRoutes::normalizeRequestPath('/')['redirectNeeded']);
        self::assertSame('en', CompileRoutes::detectLocale('/en/about', 'ru', ['ru', 'en']));
        self::assertSame('ru', CompileRoutes::detectLocale('/about', 'ru', ['ru', 'en']));

        $this->assertThrowsCode('invalid_cms_segment', static fn (): string => CompileRoutes::normalizeCmsSegment(''));
        $this->assertThrowsCode('invalid_cms_segment', static fn (): string => CompileRoutes::normalizeCmsSegment('bad/slug'));
        $this->assertThrowsCode('invalid_cms_segment', static fn (): string => CompileRoutes::normalizeCmsSegment('has space'));
        $this->assertThrowsCode('dot_segment_forbidden', static fn (): array => CompileRoutes::normalizeRequestPath('/a/../b'));
        $this->assertThrowsCode('encoded_separator', static fn (): array => CompileRoutes::normalizeRequestPath('/a%2Fb'));
        $this->assertThrowsCode('double_encoded_separator', static fn (): array => CompileRoutes::normalizeRequestPath('/a%252Fb'));
        $this->assertThrowsCode('empty_path_segment', static fn (): array => CompileRoutes::normalizeRequestPath('/a//b'));
    }

    public function test_compiles_pages_rejects_reserved_prefixes_collisions_and_redirect_cycles(): void
    {
        $compiler = new CompileRoutes;

        $nodes = [
            'home' => ['ru' => $this->pageRevision('home', 'ru', null, 'home')],
            'about' => ['ru' => $this->pageRevision('about', 'ru', null, 'about')],
            'team' => ['ru' => $this->pageRevision('team', 'ru', 'about', 'team')],
        ];

        $map = $compiler->handle($this->scope(), $nodes, new RouteContributions(generation: 1, canonicalDomain: 'example.com'));
        $paths = array_map(static fn (RouteEntry $e): string => $e->normalizedPath, $map->entries);
        self::assertSame(['/', '/about', '/about/team'], $paths);
        self::assertCount(3, $map->sitemap);

        // Reserved prefix collision
        $this->assertThrowsCode('reserved_prefix_conflict', fn (): RouteMap => $compiler->handle(
            $this->scope(),
            ['bad' => ['ru' => $this->pageRevision('bad', 'ru', null, 'admin')]],
            new RouteContributions(generation: 1, canonicalDomain: 'example.com'),
        ));

        // Duplicate route collision
        $this->assertThrowsCode('route_conflict', fn (): RouteMap => $compiler->handle(
            $this->scope(),
            [
                'p1' => ['ru' => $this->pageRevision('p1', 'ru', null, 'dup')],
                'p2' => ['ru' => $this->pageRevision('p2', 'ru', null, 'dup')],
            ],
            new RouteContributions(generation: 1, canonicalDomain: 'example.com'),
        ));

        // Redirect cycle
        $this->assertThrowsCode('redirect_cycle', fn (): RouteMap => $compiler->handle(
            $this->scope(),
            [],
            new RouteContributions(
                generation: 1,
                canonicalDomain: 'example.com',
                entries: [
                    new RouteContribution('ru', '/a', 'ext', 't1', kind: 'redirect', redirectToPath: '/b'),
                    new RouteContribution('ru', '/b', 'ext', 't2', kind: 'redirect', redirectToPath: '/a'),
                ],
            ),
        ));
    }

    private function pageRevision(string $nodeId, string $locale, ?string $parentId, string $slug): Revision
    {
        return new Revision(
            key: new RevisionKey(new DocumentKey($this->scope(), $nodeId, $locale), 1),
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            body: new PageBody($parentId, $slug, ['index' => true], []),
            authorId: 'u1',
            source: 'test',
            documentHash: str_repeat('a', 64),
            createdAt: new DateTimeImmutable('2026-12-26T00:00:00Z'),
        );
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected PublicationException '{$expectedCode}'.");
        } catch (PublicationException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }

    private function scope(): SiteScope
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }
}
