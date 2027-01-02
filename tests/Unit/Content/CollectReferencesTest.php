<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\InternalLink;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\ReferenceEntry;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[CoversClass(CollectReferences::class)]
final class CollectReferencesTest extends TestCase
{
    private ?ExecutionContext $scope = null;

    private ?CollectReferences $collector = null;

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
        $this->collector = new CollectReferences;
    }

    public function test_collects_section_file_collection_node_and_nested_references_in_order(): void
    {
        $key = new DocumentKey($this->scope(), 'home', 'ru');
        $doc = new DraftDocument(
            1,
            1,
            NodeKind::Page,
            $key,
            3,
            null,
            new PageBody(null, 'home', [], [
                'main' => new Slot('main', [
                    new Placement(
                        instance: 'hero-1',
                        type: 'core.hero',
                        schemaVersion: 1,
                        preset: 'shared-hero',
                        overrides: [
                            'link' => ['label' => 'About', 'nodeId' => 'about'],
                            'image' => ['fileRef' => 'file-99', 'alt' => 'Hero', 'decorative' => false],
                            'collection' => 'featured',
                        ],
                        slots: [
                            'actions' => new Slot('actions', [
                                new Placement('cta-1', 'core.cta', 1, overrides: [
                                    'target' => ['label' => 'Contact', 'nodeId' => 'contact'],
                                ]),
                            ]),
                        ],
                    ),
                ]),
            ]),
        );

        $validated = new ValidatedDocument($doc, $doc->canonicalHash(), []);
        $refs = $this->collector()->handle($this->scope(), $validated, new RevisionKey($key, 7));

        $summary = array_map(
            static fn (ReferenceEntry $e): array => [$e->sourceKey, $e->kind, $e->fieldId, $e->target, $e->location, $e->ordinal],
            $refs->entries,
        );

        self::assertSame([
            ['home/r7', 'section', 'preset', 'shared-hero', ['slot' => 'main', 'instanceChain' => ['hero-1']], 1],
            ['home/r7', 'collection', 'collection', 'core.hero/featured', ['slot' => 'main', 'instanceChain' => ['hero-1']], 2],
            ['home/r7', 'file', 'image', 'file-99', ['slot' => 'main', 'instanceChain' => ['hero-1']], 3],
            ['home/r7', 'node', 'link', 'about', ['slot' => 'main', 'instanceChain' => ['hero-1']], 4],
            ['home/r7', 'node', 'target', 'contact', ['slot' => 'actions', 'instanceChain' => ['hero-1', 'cta-1']], 5],
        ], $summary);
    }

    public function test_collects_section_preset_and_menu_node_references(): void
    {
        $secKey = new DocumentKey($this->scope(), 'sec-child', 'ru');
        $secDoc = new DraftDocument(1, 1, NodeKind::Section, $secKey, 2, null, new SectionBody(['preset' => 'sec-parent']));
        $secRefs = $this->collector()->handle($this->scope(), new ValidatedDocument($secDoc, $secDoc->canonicalHash(), []));

        self::assertCount(1, $secRefs->entries);
        self::assertSame('sec-child/d2', $secRefs->entries[0]->sourceKey);
        self::assertSame('section', $secRefs->entries[0]->kind);
        self::assertSame('sec-parent', $secRefs->entries[0]->target);

        $menuKey = new DocumentKey($this->scope(), 'nav', 'ru');
        $menuDoc = new DraftDocument(1, 1, NodeKind::Menu, $menuKey, 1, null, new MenuBody([
            new InternalLink('Home', 'home'),
            new InternalLink('External', null, 'https://example.com'),
            new InternalLink('About', 'about'),
        ]));
        $menuRefs = $this->collector()->handle($this->scope(), new ValidatedDocument($menuDoc, $menuDoc->canonicalHash(), []));

        self::assertCount(2, $menuRefs->entries);
        self::assertSame('home', $menuRefs->entries[0]->target);
        self::assertSame('about', $menuRefs->entries[1]->target);

        $nestedMenuDoc = new DraftDocument(1, 1, NodeKind::Menu, $menuKey, 1, null, new MenuBody([
            new InternalLink('Products', 'products', children: [
                new InternalLink('Pricing', 'pricing'),
                new InternalLink('External', null, 'https://example.com'),
            ]),
        ]));
        $nestedRefs = $this->collector()->handle($this->scope(), new ValidatedDocument($nestedMenuDoc, $nestedMenuDoc->canonicalHash(), []));
        // Only top-level menu items are indexed in cms_references until a backfill migration runs.
        self::assertSame(
            [['products', ['item' => 0]]],
            array_map(static fn (ReferenceEntry $e): array => [$e->target, $e->location], $nestedRefs->entries),
        );
        $rawRefs = $this->collector()->collectDocumentArray([
            'items' => [
                ['label' => 'Products', 'nodeId' => 'products', 'children' => [['label' => 'Pricing', 'nodeId' => 'pricing']]],
                ['label' => 'Legacy', 'targetNodeId' => 'legacy'],
            ],
        ], 'nav/r1');
        self::assertSame(
            [['products', ['item' => 0]], ['legacy', ['item' => 1]]],
            array_map(static fn (ReferenceEntry $e): array => [$e->target, $e->location], $rawRefs->entries),
        );
        self::assertSame('nav/d1', $menuRefs->entries[0]->sourceKey);
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }

    private function collector(): CollectReferences
    {
        return $this->collector ?? throw new \LogicException('Fixture not initialized.');
    }
}
