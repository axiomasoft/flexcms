<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Access\GuestPrincipal;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\EffectiveValues;
use Flex\Content\Documents\InternalLink;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\BlockSpec;
use Flex\Render\Data\ReleaseAssets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[CoversClass(ValidateDocument::class)]
final class ValidateDocumentTest extends TestCase
{
    private ?ExecutionContext $scope = null;

    private ?ValidateDocument $validator = null;

    protected function setUp(): void
    {
        $this->scope = new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );

        $heroSpec = new BlockSpec(
            key: 'core.hero',
            owner: 'flexcms/content',
            schemaVersion: 1,
            viewContract: 1,
            allowedSlots: ['main'],
            fields: [
                'title' => ['type' => 'text', 'required' => true, 'max' => 80],
                'limit' => ['type' => 'integer', 'min' => 1, 'max' => 10, 'default' => 4],
            ],
            variants: ['default' => [], 'wide' => []],
            allowFallback: ['default' => false, 'wide' => true],
            baseCss: [],
            publicData: [],
            childSlots: ['actions'],
        );

        $ctaSpec = new BlockSpec(
            key: 'core.cta',
            owner: 'flexcms/content',
            schemaVersion: 1,
            viewContract: 1,
            allowedSlots: ['actions'],
            fields: [
                'label' => ['type' => 'text', 'required' => true],
            ],
            variants: ['default' => []],
            allowFallback: ['default' => false],
            baseCss: [],
            publicData: [],
        );

        $registry = new BlockRegistry(
            releaseId: 'b1',
            baseRelease: 'b1',
            profile: 'cms',
            blocks: ['core.hero' => $heroSpec, 'core.cta' => $ctaSpec],
            themes: [],
            projects: [],
            assets: new ReleaseAssets('b1', 'b1', 'cms', [], [], [], 'manifest.json', '/tmp', []),
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: '/tmp',
            checksum: str_repeat('a', 64),
        );

        $this->validator = new ValidateDocument($registry);
    }

    public function test_accepts_valid_page_section_and_menu_documents(): void
    {
        $page = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->scope(), 'home', 'ru'),
            version: 1,
            baseRevision: null,
            body: new PageBody(null, 'home', ['title' => 'Home'], [
                'main' => new Slot('main', [
                    new Placement(
                        instance: 'h1',
                        type: 'core.hero',
                        schemaVersion: 1,
                        variant: 'wide',
                        overrides: ['title' => 'Welcome'],
                        slots: [
                            'actions' => new Slot('actions', [
                                new Placement('c1', 'core.cta', 1, overrides: ['label' => 'Go']),
                            ]),
                        ],
                    ),
                ]),
            ]),
        );

        $validated = $this->validator()->handle($this->scope(), GuestPrincipal::instance(), $page);
        self::assertSame($page->canonicalHash(), $validated->canonicalHash);
        self::assertArrayHasKey('h1', $validated->instanceIndex);
        self::assertArrayHasKey('c1', $validated->instanceIndex);
        self::assertSame(['h1', 'c1'], $validated->instanceIndex['c1']['instanceChain']);

        $section = new DraftDocument(
            1,
            1,
            NodeKind::Section,
            new DocumentKey($this->scope(), 'sec-1', 'ru'),
            1,
            null,
            new SectionBody(['title' => 'Shared Hero']),
        );
        self::assertSame($section->canonicalHash(), $this->validator()->handle($this->scope(), GuestPrincipal::instance(), $section)->canonicalHash);

        $menu = new DraftDocument(
            1,
            1,
            NodeKind::Menu,
            new DocumentKey($this->scope(), 'main-menu', 'ru'),
            1,
            null,
            new MenuBody([new InternalLink('Docs', null, 'https://example.com/docs')]),
        );
        self::assertSame($menu->canonicalHash(), $this->validator()->handle($this->scope(), GuestPrincipal::instance(), $menu)->canonicalHash);
    }

    public function test_rejects_invalid_site_block_slot_variant_duplicate_field_and_depth(): void
    {
        $otherScope = new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-2'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: $this->scope()->restoreEpoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $wrongSite = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($otherScope, 's', 'ru'), 1, null, new SectionBody([]));
        $this->assertThrowsCode('site_mismatch', fn (): ValidatedDocument => $this->validator()->handle($this->scope(), GuestPrincipal::instance(), $wrongSite));

        $this->assertThrowsCode('unknown_block', fn () => $this->validatePage([
            new Placement('b1', 'unknown.block', 1),
        ]));

        $this->assertThrowsCode('schema_version_mismatch', fn () => $this->validatePage([
            new Placement('b1', 'core.hero', 2, overrides: ['title' => 'Hi']),
        ]));

        $this->assertThrowsCode('forbidden_slot', fn () => $this->validatePage([
            new Placement('b1', 'core.cta', 1, overrides: ['label' => 'Go']),
        ]));

        $this->assertThrowsCode('unknown_variant', fn () => $this->validatePage([
            new Placement('b1', 'core.hero', 1, variant: 'tiny', overrides: ['title' => 'Hi']),
        ]));

        $this->assertThrowsCode('duplicate_instance', fn () => $this->validatePage([
            new Placement('dup', 'core.hero', 1, overrides: ['title' => 'A']),
            new Placement('dup', 'core.hero', 1, overrides: ['title' => 'B']),
        ]));

        $this->assertThrowsCode('unknown_field', fn () => $this->validatePage([
            new Placement('h1', 'core.hero', 1, overrides: ['title' => 'A', 'bogus' => 1]),
        ]));

        $this->assertThrowsCode('required_field_missing', fn () => $this->validatePage([
            new Placement('h1', 'core.hero', 1),
        ]));

        $this->assertThrowsCode('field_out_of_range', fn () => $this->validatePage([
            new Placement('h1', 'core.hero', 1, overrides: ['title' => 'A', 'limit' => 999]),
        ]));
    }

    public function test_rejects_section_cycles(): void
    {
        $section = new DraftDocument(
            1,
            1,
            NodeKind::Section,
            new DocumentKey($this->scope(), 'sec-a', 'ru'),
            1,
            null,
            new SectionBody(['preset' => 'sec-b']),
        );

        $this->assertThrowsCode(
            'section_cycle',
            fn (): ValidatedDocument => $this->validator()->handle($this->scope(), GuestPrincipal::instance(), $section, new EffectiveValues(sharedSections: ['sec-b' => ['values' => ['preset' => 'sec-a']]])),
        );
    }

    /** @param list<Placement> $placements */
    private function validatePage(array $placements): void
    {
        $doc = new DraftDocument(
            1,
            1,
            NodeKind::Page,
            new DocumentKey($this->scope(), 'home', 'ru'),
            1,
            null,
            new PageBody(null, 'home', [], ['main' => new Slot('main', $placements)]),
        );
        $this->validator()->handle($this->scope(), GuestPrincipal::instance(), $doc);
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected ContentException '{$expectedCode}'.");
        } catch (ContentException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }

    private function validator(): ValidateDocument
    {
        return $this->validator ?? throw new \LogicException('Fixture not initialized.');
    }
}
