<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\ExecutionContext;
use CoreX\Context\ScopeDimension;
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
use Tenant\Enums\IsolationMode;

#[CoversClass(CompileRoutes::class)]
final class CompileRoutesTest extends TestCase
{
    private ?ExecutionContext $ctx = null;

    protected function setUp(): void
    {
        $this->ctx = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
        );
    }

    public function test_normalizes_cms_segments_and_request_paths_including_1536b_and_nfc(): void
    {
        self::assertSame('about-us', CompileRoutes::normalizeCmsSegment('about-us'));
        self::assertSame('О-нас', CompileRoutes::normalizeCmsSegment('О-нас'));
        self::assertSame('/about', CompileRoutes::normalizeRequestPath('/about/')['normalized']);
        self::assertTrue(CompileRoutes::normalizeRequestPath('/about/')['redirectNeeded']);
        self::assertFalse(CompileRoutes::normalizeRequestPath('/')['redirectNeeded']);
        self::assertSame('en', CompileRoutes::detectLocale('/en/about', 'ru', ['ru', 'en']));
        self::assertSame('ru', CompileRoutes::detectLocale('/about', 'ru', ['ru', 'en']));

        // NFD -> NFC triggers canonical redirect
        $nfd = "/cafe\u{0301}";
        $normNfd = CompileRoutes::normalizeRequestPath($nfd);
        self::assertSame('/café', $normNfd['normalized']);
        self::assertTrue($normNfd['redirectNeeded']);

        // Exact 1536 bytes passes; 1537 bytes fails
        $exact1536 = '/'.str_repeat('a', 1535);
        self::assertSame(1536, strlen(CompileRoutes::normalizeRequestPath($exact1536)['normalized']));
        $this->assertThrowsCode('path_too_long', static fn (): array => CompileRoutes::normalizeRequestPath('/'.str_repeat('a', 1536)));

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

        $map = $compiler->handle($this->ctx(), $nodes, new RouteContributions(canonicalDomain: 'example.com', releaseNo: 1));
        $paths = array_map(static fn (RouteEntry $e): string => $e->normalizedPath, $map->entries);
        self::assertSame(['/', '/about', '/about/team'], $paths);
        self::assertCount(3, $map->sitemap);

        // Cross-locale path collision
        $this->assertThrowsCode('cross_locale_path_conflict', fn (): RouteMap => $compiler->compileDocumentRoutes(
            $this->ctx(),
            [],
            new RouteContributions(
                canonicalDomain: 'example.com',
                entries: [
                    new RouteContribution('ru', '/about', 'cms.page', 'doc-ru', kind: 'canonical'),
                    new RouteContribution('en', '/about', 'cms.page', 'doc-en', kind: 'canonical'),
                ],
                releaseNo: 1,
            ),
        ));

        // Reserved prefix collision
        $this->assertThrowsCode('reserved_prefix_conflict', fn (): RouteMap => $compiler->handle(
            $this->ctx(),
            ['bad' => ['ru' => $this->pageRevision('bad', 'ru', null, 'admin')]],
            new RouteContributions(canonicalDomain: 'example.com', releaseNo: 1),
        ));

        // Duplicate route collision
        $this->assertThrowsCode('route_conflict', fn (): RouteMap => $compiler->handle(
            $this->ctx(),
            [
                'p1' => ['ru' => $this->pageRevision('p1', 'ru', null, 'dup')],
                'p2' => ['ru' => $this->pageRevision('p2', 'ru', null, 'dup')],
            ],
            new RouteContributions(canonicalDomain: 'example.com', releaseNo: 1),
        ));

        // Redirect cycle
        $this->assertThrowsCode('redirect_cycle', fn (): RouteMap => $compiler->handle(
            $this->ctx(),
            [],
            new RouteContributions(
                canonicalDomain: 'example.com',
                entries: [
                    new RouteContribution('ru', '/a', 'ext', 't1', kind: 'redirect', redirectToPath: '/b'),
                    new RouteContribution('ru', '/b', 'ext', 't2', kind: 'redirect', redirectToPath: '/a'),
                ],
                releaseNo: 1,
            ),
        ));

        // Gone entry compiles as non-indexable gone
        $goneMap = $compiler->compileDocumentRoutes(
            $this->ctx(),
            [],
            new RouteContributions(
                canonicalDomain: 'example.com',
                goneEntries: [['path' => '/retired', 'locale' => 'ru', 'owner' => 'cms.page', 'target' => 'old-doc']],
                releaseNo: 1,
            ),
        );
        self::assertCount(1, $goneMap->entries);
        self::assertSame('gone', $goneMap->entries[0]->kind);
        self::assertFalse($goneMap->entries[0]->indexable);
    }

    private function pageRevision(string $nodeId, string $locale, ?string $parentId, string $slug): Revision
    {
        $legacyScope = new SiteScope(
            '01950000-0000-7000-8000-000000000001',
            '01950000-0000-7000-8000-000000000010',
            null,
            '01950000-0000-7000-8000-000000000100',
            'ru',
            new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64)),
            1,
        );

        return new Revision(
            key: new RevisionKey(new DocumentKey($legacyScope, $nodeId, $locale), 1),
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

    private function ctx(): ExecutionContext
    {
        return $this->ctx ?? throw new \LogicException('Fixture not initialized.');
    }
}
