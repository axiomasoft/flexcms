<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\DraftConflict;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\FormState;
use FlexCMS\Content\Exceptions\ContentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DraftConflict::class)]
final class DraftConflictTest extends TestCase
{
    public function test_computes_field_changes_and_reads_base_values_across_metadata_section_and_nested_slots(): void
    {
        $base = $this->formState();
        $patch = new DraftPatch(
            nodeId: 'home',
            locale: 'ru',
            expectedVersion: 1,
            schemaRef: 's1',
            operationKey: 'op-1',
            operations: [
                ['op' => 'set_page_metadata', 'slug' => 'new-home', 'seo' => ['title' => 'New Title']],
                ['op' => 'set_field', 'instance' => 'child-1', 'fieldId' => 'label', 'value' => 'Updated'],
                ['op' => 'reset_field', 'instance' => 'hero-1', 'fieldId' => 'title'],
                ['op' => 'set_variant', 'instance' => 'hero-1', 'variant' => 'compact'],
            ],
        );

        $rows = DraftConflict::changes($base, $patch);

        self::assertCount(5, $rows);

        self::assertSame('slug', $rows[0]['fieldId']);
        self::assertSame('new-home', $rows[0]['mine']);
        self::assertSame(['value' => 'home', 'mode' => 'metadata'], $rows[0]['base']);

        self::assertSame('title', $rows[1]['fieldId']);
        self::assertSame('New Title', $rows[1]['mine']);
        self::assertSame(['value' => 'Old Title', 'mode' => 'metadata'], $rows[1]['base']);

        self::assertSame('label', $rows[2]['fieldId']);
        self::assertSame('child-1', $rows[2]['instance']);
        self::assertSame('Updated', $rows[2]['mine']);
        self::assertSame('Original', $rows[2]['base']['value']);
        self::assertSame('local', $rows[2]['base']['mode']);
        self::assertSame(['core.cta', 1, null], $rows[2]['base']['binding']);

        self::assertSame('title', $rows[3]['fieldId']);
        self::assertNull($rows[3]['mine']);
        self::assertSame('Hero', $rows[3]['base']['value']);

        self::assertSame('variant', $rows[4]['fieldId']);
        self::assertSame('compact', $rows[4]['mine']);
        self::assertSame('default', $rows[4]['base']['value']);
    }

    public function test_rejects_structural_operations_and_unavailable_or_locked_fields(): void
    {
        $base = $this->formState();

        $structural = new DraftPatch('home', 'ru', 1, 's1', 'op-move', [
            ['op' => 'reorder', 'slot' => 'main', 'order' => ['hero-1']],
        ]);
        $this->assertThrowsCode('structure_changed', static fn (): array => DraftConflict::changes($base, $structural));

        $presetRebind = new DraftPatch('sec', 'ru', 1, 's1', 'op-preset', [
            ['op' => 'set_section_field', 'fieldId' => 'preset', 'value' => 'other'],
        ]);
        $this->assertThrowsCode('structure_changed', static fn (): array => DraftConflict::changes($base, $presetRebind));

        $locked = new DraftPatch('home', 'ru', 1, 's1', 'op-lock', [
            ['op' => 'set_field', 'instance' => 'hero-1', 'fieldId' => 'lockedField', 'value' => 'hack'],
        ]);
        $this->assertThrowsCode('field_unavailable', static fn (): array => DraftConflict::changes($base, $locked));

        $missingBlock = new DraftPatch('home', 'ru', 1, 's1', 'op-miss', [
            ['op' => 'set_field', 'instance' => 'gone', 'fieldId' => 'title', 'value' => 'x'],
        ]);
        $this->assertThrowsCode('field_unavailable', static fn (): array => DraftConflict::changes($base, $missingBlock));
    }

    private function formState(): FormState
    {
        return new FormState(
            nodeId: 'home',
            locale: 'ru',
            kind: NodeKind::Page,
            expectedVersion: 1,
            baseRevision: 1,
            schemaRef: 's1',
            slots: [
                'main' => [
                    [
                        'instance' => 'hero-1',
                        'type' => 'core.hero',
                        'schemaVersion' => 1,
                        'preset' => null,
                        'variant' => 'default',
                        'fields' => [
                            'title' => ['value' => 'Hero', 'mode' => 'local', 'origin' => ['locked' => false], 'spec' => ['allowedLayers' => ['local']]],
                            'lockedField' => ['value' => 'Fixed', 'mode' => 'locked', 'origin' => ['locked' => true], 'spec' => ['allowedLayers' => ['locked']]],
                        ],
                        'slots' => [
                            'actions' => [
                                [
                                    'instance' => 'child-1',
                                    'type' => 'core.cta',
                                    'schemaVersion' => 1,
                                    'preset' => null,
                                    'variant' => 'default',
                                    'fields' => [
                                        'label' => ['value' => 'Original', 'mode' => 'local', 'origin' => ['locked' => false], 'spec' => ['allowedLayers' => ['local']]],
                                    ],
                                    'slots' => [],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            sectionValues: ['headline' => 'Shared'],
            slug: 'home',
            seo: ['title' => 'Old Title'],
            parentId: null,
        );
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
}
