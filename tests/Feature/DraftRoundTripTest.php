<?php

declare(strict_types=1);

namespace Tests\Feature;

use CoreX\Access\Roles\RoleAdministration;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\FieldSchemaValidator;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\DraftVersion;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewSelection;
use FlexCMS\Content\Preview\PreviewTicketStore;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Content\SaveDraft;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Content\ContentTestCase;

require_once __DIR__.'/Content/ContentTestCase.php';

/**
 * T09 mandatory round-trip tests from plan/product-launch/wave1/tasks/T09.md:
 * KeepOpaqueField, ExplicitEmpty, NestedCopy, LateSave, LostRole.
 */
final class DraftRoundTripTest extends ContentTestCase
{
    /**
     * KeepOpaqueField:
     * Old form only renders a subset of fields (heading, text) while server schema also has optional
     * `eyebrow` + `image` + hidden placement. Editing heading & reordering blocks preserves server-known
     * opaque fields and hidden placements untouched, while client-injected unknown field fails (422).
     */
    public function testKeepOpaqueField(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();

        // Extended server schema for core.text-media adding optional server-known `eyebrow` field absent from old form.
        $textMediaExtended = $this->registry->require('core.text-media')->toEditorDescriptor();
        $textMediaExtended['fields']['eyebrow'] = ['type' => 'text', 'max' => 80, 'required' => false];
        $extraSchemas = ['core.text-media' => $textMediaExtended];

        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);
        $mapper = new PageDraftMapper(
            registry: $this->registry,
            extraBlockSchemas: $extraSchemas,
            sharedSections: ['weekly' => ['revision' => 'w1', 'values' => ['limit' => 6]]],
            themeDefaultsByBlock: ['studio.pickup-points' => ['limit' => 3]],
        );
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);

        $initialDoc = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->siteA, 'delivery', 'ru'),
            version: 0,
            baseRevision: null,
            body: new PageBody(
                parentId: null,
                slug: 'delivery',
                seo: ['title' => 'Выдача', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'intro-2',
                            type: 'core.text-media',
                            schemaVersion: 1,
                            variant: 'default',
                            overrides: [
                                'heading' => 'Выдача',
                                'text' => 'Как найти пункт',
                                'eyebrow' => 'Серверное поле вне старой формы',
                                'image' => ['fileRef' => 'f7', 'alt' => 'Вывеска над входом', 'decorative' => false],
                            ],
                        ),
                        new Placement(
                            instance: 'front-7',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'compact',
                            preset: 'weekly',
                            overrides: [
                                'collection' => 'city',
                            ],
                        ),
                        new Placement(
                            instance: 'hidden-9',
                            type: 'core.text-media',
                            schemaVersion: 1,
                            variant: 'default',
                            overrides: [
                                'heading' => 'Скрытый служебный блок',
                                'text' => 'Недоступен редактору в форме',
                            ],
                        ),
                    ]),
                ],
            ),
        );

        $this->asStaffA(function () use ($saver, $mapper, $rows, $initialDoc): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            // Seed d1
            $r1 = $saver->handle(
                $this->siteA,
                $viewer,
                new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'seed-opaque-1', []),
                initialDocument: $initialDoc,
                sharedSections: ['weekly' => ['revision' => 'w1', 'values' => ['limit' => 6]]],
            );
            self::assertSame(1, $r1->version);

            $d1 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d1);

            // 1. Zero-diff round-trip: old form only renders ['heading', 'text'] and hides 'hidden-9'.
            // Inherited front-7.limit=6 is displayed, NOT locally overridden. Opening & saving produces ZERO operations!
            $oldForm = $mapper->toForm(
                scope: $this->siteA,
                viewer: $viewer,
                document: $d1,
                visibleFieldsByBlock: ['core.text-media' => ['heading', 'text']],
                hiddenInstances: ['hidden-9'],
            );
            self::assertSame(6, $oldForm->slots['main'][1]['fields']['limit']['value']);
            self::assertSame('inherit', $oldForm->slots['main'][1]['fields']['limit']['mode']);
            self::assertArrayNotHasKey('eyebrow', $oldForm->slots['main'][0]['fields']);
            self::assertArrayNotHasKey('image', $oldForm->slots['main'][0]['fields']);
            self::assertCount(2, $oldForm->slots['main']); // hidden-9 excluded from visible form

            $noopPatch = $mapper->patch($this->siteA, $viewer, $oldForm, $d1, 'noop-1');
            self::assertTrue($noopPatch->isEmpty(), 'Opening and saving form without edits must produce empty patch');

            // 2. Old form edits heading and swaps order [front-7, intro-2] while echoing inherited limit=6 untouched.
            $editedSlots = $oldForm->slots;
            $editedSlots['main'][0]['fields']['heading'] = [
                'mode' => 'local',
                'value' => 'Как получить заказ',
                'dirty' => true,
                'origin' => $editedSlots['main'][0]['fields']['heading']['origin'],
            ];
            $editedSlots['main'] = [$editedSlots['main'][1], $editedSlots['main'][0]];
            $editedForm = $oldForm->withSlots($editedSlots);

            $patch = $mapper->patch($this->siteA, $viewer, $editedForm, $d1, 'edit-opaque-2');
            $r2 = $saver->handle(
                $this->siteA,
                $viewer,
                $patch,
                sharedSections: ['weekly' => ['revision' => 'w1', 'values' => ['limit' => 6]]],
            );
            self::assertSame(2, $r2->version);

            // Verify in fresh PG connection that ONLY heading & order changed, while eyebrow, image, hidden-9 survived
            // AND front-7.limit was NOT materialized locally!
            $persistedRows = $this->readRowsInFreshConnection('cms_drafts', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
                'locale' => 'ru',
            ]);
            self::assertCount(1, $persistedRows);
            self::assertSame(2, (int) $persistedRows[0]['version']);

            $savedDoc = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($savedDoc);
            /** @var PageBody $body */
            $body = $savedDoc->body;
            $main = $body->slots['main']->placements;

            self::assertSame(['front-7', 'intro-2', 'hidden-9'], array_map(static fn (Placement $p): string => $p->instance, $main));
            self::assertArrayNotHasKey('limit', $main[0]->overrides, 'Inherited limit must NOT be materialized locally');
            self::assertSame('Как получить заказ', $main[1]->overrides['heading']);
            self::assertSame('Серверное поле вне старой формы', $main[1]->overrides['eyebrow']);
            self::assertSame('f7', $main[1]->overrides['image']['fileRef']);
            self::assertSame('Скрытый служебный блок', $main[2]->overrides['heading']);

            // 3. Negative probe: client injects an unknown field into form -> 422 unknown_field, DB unchanged!
            $beforeNeg = $this->dbSnapshot();
            $badSlots = $editedForm->slots;
            $badSlots['main'][1]['fields']['templatePath'] = ['mode' => 'local', 'value' => '/etc/passwd', 'dirty' => true];
            try {
                $mapper->patch($this->siteA, $viewer, $editedForm->withSlots($badSlots), $savedDoc, 'neg-unknown');
                self::fail('Expected unknown_field rejection');
            } catch (ContentException $e) {
                self::assertSame('unknown_field', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }
            self::assertSame($beforeNeg, $this->dbSnapshot());
        });
    }

    /**
     * ExplicitEmpty:
     * Distinguishes explicit null, false, 0, [] from omitted inheritance across ResolveField, PageDraftMapper,
     * and PostgreSQL JSONB persistence. Also checks all 8 cases from presence.json, strict integer limit 1..12
     * rejection of 0/'8'/null/false/[], reset deleting ONLY local key, locked value protection, and narrowed max diagnostics.
     */
    public function testExplicitEmpty(): void
    {
        $resolver = new ResolveField();

        // 1. All 8 canonical vectors from plan/examples/blocks/fixtures/cases/presence.json
        $presence = json_decode(
            (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/cases/presence.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertCount(8, $presence);
        foreach ($presence as $idx => $case) {
            $resolved = $resolver->handle('value', $case['layers'], static fn (mixed $v): bool => true);
            self::assertTrue($resolved['present'], "presence case #{$idx}");
            self::assertSame($case['expected'][0], $resolved['source'], "presence source #{$idx}");
            self::assertSame($case['expected'][1], $resolved['value'], "presence value #{$idx}");
            self::assertSame($case['expected'][0] === 'locked', $resolved['locked'], "presence locked #{$idx}");
            // Exact DTO key check (no extra keys).
            self::assertSame(['present', 'value', 'source', 'locked'], array_keys($resolved));
        }
        // Omitted everywhere returns exact 1-key ['present' => false]
        self::assertSame(['present' => false], $resolver->handle('missing', ['local' => [], 'shared' => []], static fn (): bool => true));

        // 2. Strict type checks on limit (integer 1..12): 0, '8', null, false, [], 13 all fail with field_out_of_range (422)
        $limitAccepts = static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12;
        foreach ([0, '8', null, false, [], 13] as $badLimit) {
            try {
                $resolver->handle('limit', ['local' => ['limit' => $badLimit], 'shared' => ['limit' => 6]], $limitAccepts);
                self::fail('Expected field_out_of_range for bad limit');
            } catch (ContentException $e) {
                self::assertSame('field_out_of_range', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
                self::assertSame('field_out_of_range/local/limit', $e->getMessage());
            }
        }

        // 3. Narrowed max diagnostic (max 12 -> 5): local=4 is effective, but shadowed shared=8 is diagnosed without clamping!
        $narrowAccepts = static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 5;
        $origin = $resolver->explain(
            'limit',
            ['local' => ['limit' => 4], 'shared' => ['limit' => 8], 'theme' => ['limit' => 3]],
            $narrowAccepts,
        );
        self::assertSame(4, $origin->value);
        self::assertSame('local', $origin->source);
        self::assertCount(1, $origin->shadowedViolations);
        self::assertSame('shared', $origin->shadowedViolations[0]['source']);
        self::assertSame(8, $origin->shadowedViolations[0]['value']);
        self::assertSame('field_out_of_range/shared/limit', $origin->afterReset['error'] ?? null);

        // 4. Full PG round-trip with nullable, bool, counter=0, empty list=[], and omitted field
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $extraSchemas = [
            'core.explicit-test' => [
                'key' => 'core.explicit-test',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['main'],
                'allowedVariants' => ['default'],
                'fields' => [
                    'note' => ['type' => 'text', 'max' => 120, 'nullable' => true, 'required' => false, 'default' => 'default-note'],
                    'enabled' => ['type' => 'boolean', 'default' => true],
                    'counter' => ['type' => 'integer', 'min' => 0, 'max' => 100, 'default' => 5],
                    'tags' => ['type' => 'list', 'default' => ['a', 'b']],
                    'inherited' => ['type' => 'integer', 'min' => 1, 'max' => 12, 'default' => 2],
                ],
            ],
        ];
        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);
        $mapper = new PageDraftMapper(
            registry: $this->registry,
            extraBlockSchemas: $extraSchemas,
            sharedSections: ['weekly' => ['revision' => 'w1', 'values' => [
                'note' => 'shared-note',
                'enabled' => true,
                'counter' => 9,
                'tags' => ['shared'],
                'inherited' => 6,
            ]]],
            lockedValuesByInstance: ['exp-1' => []],
        );
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);

        $initial = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->siteA, 'delivery', 'ru'),
            version: 0,
            baseRevision: null,
            body: new PageBody(null, 'delivery', ['title' => 'Empty Test', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement(
                        instance: 'exp-1',
                        type: 'core.explicit-test',
                        schemaVersion: 1,
                        variant: 'default',
                        preset: 'weekly',
                        overrides: [
                            'note' => null,
                            'enabled' => false,
                            'counter' => 0,
                            'tags' => [],
                            // 'inherited' intentionally omitted!
                        ],
                    ),
                ]),
            ]),
        );

        $this->asStaffA(function () use ($saver, $mapper, $rows, $initial, $resolver): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);
            $shared = ['weekly' => ['revision' => 'w1', 'values' => [
                'note' => 'shared-note',
                'enabled' => true,
                'counter' => 9,
                'tags' => ['shared'],
                'inherited' => 6,
            ]]];

            $r1 = $saver->handle(
                $this->siteA,
                $viewer,
                new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'exp-seed-1', []),
                initialDocument: $initial,
                sharedSections: $shared,
            );
            self::assertSame(1, $r1->version);

            $loaded = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($loaded);
            /** @var PageBody $body */
            $body = $loaded->body;
            $ov = $body->slots['main']->placements[0]->overrides;

            // Exact PHP types preserved through PostgreSQL JSONB!
            self::assertTrue(array_key_exists('note', $ov));
            self::assertNull($ov['note']);
            self::assertFalse($ov['enabled']);
            self::assertSame(0, $ov['counter']);
            self::assertSame([], $ov['tags']);
            self::assertFalse(array_key_exists('inherited', $ov));

            // Effective resolution: ONLY omitted 'inherited' takes shared value 6; all four explicit empties remain local!
            $form = $mapper->toForm($this->siteA, $viewer, $loaded, sharedSectionsOverride: $shared);
            $fields = $form->slots['main'][0]['fields'];
            self::assertSame('explicit_null', $fields['note']['mode']);
            self::assertNull($fields['note']['value']);
            self::assertSame('local', $fields['note']['origin']['source']);

            self::assertSame('local', $fields['enabled']['mode']);
            self::assertFalse($fields['enabled']['value']);
            self::assertSame('local', $fields['enabled']['origin']['source']);

            self::assertSame('local', $fields['counter']['mode']);
            self::assertSame(0, $fields['counter']['value']);
            self::assertSame('local', $fields['counter']['origin']['source']);

            self::assertSame('local', $fields['tags']['mode']);
            self::assertSame([], $fields['tags']['value']);
            self::assertSame('local', $fields['tags']['origin']['source']);

            self::assertSame('inherit', $fields['inherited']['mode']);
            self::assertSame(6, $fields['inherited']['value']);
            self::assertSame('shared', $fields['inherited']['origin']['source']);

            // Explicit reset of `counter` removes ONLY local key so it inherits 9 from weekly!
            $r2 = $saver->handle(
                $this->siteA,
                $viewer,
                new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'exp-reset-2', [
                    ['op' => 'reset_field', 'instance' => 'exp-1', 'fieldId' => 'counter'],
                ]),
                sharedSections: $shared,
            );
            self::assertSame(2, $r2->version);
            $afterReset = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($afterReset);
            /** @var PageBody $body2 */
            $body2 = $afterReset->body;
            $ov2 = $body2->slots['main']->placements[0]->overrides;
            self::assertFalse(array_key_exists('counter', $ov2));
            self::assertNull($ov2['note']); // other explicit empties untouched!
            self::assertFalse($ov2['enabled']);
            self::assertSame([], $ov2['tags']);

            // Locked value (code lock = 2) rejects edit (403 field_locked) while preserving hidden local value underneath!
            $beforeLock = $this->dbSnapshot();
            try {
                $saver->handle(
                    $this->siteA,
                    $viewer,
                    new DraftPatch('delivery', 'ru', 2, 'b1-studio-1', 'exp-locked-3', [
                        ['op' => 'set_field', 'instance' => 'exp-1', 'fieldId' => 'enabled', 'value' => true],
                    ]),
                    lockedValuesByInstance: ['exp-1' => ['enabled' => true]],
                    sharedSections: $shared,
                );
                self::fail('Expected 403 field_locked');
            } catch (ContentException $e) {
                self::assertSame('field_locked', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }
            self::assertSame($beforeLock, $this->dbSnapshot());
            // Unlocking restores hidden local `false` underneath!
            $unlocked = $resolver->handle('enabled', ['local' => $ov2, 'shared' => $shared['weekly']['values']], static fn (mixed $v): bool => is_bool($v));
            self::assertSame(['present' => true, 'value' => false, 'source' => 'local', 'locked' => false], $unlocked);
        });
    }

    /**
     * NestedCopy:
     * Copies a nested section containing child placements and repeating rows with itemKey.
     * Verifies fresh unique IDs for parent & children, preserved itemKey across reorder,
     * preserved preset link until explicit detach, and zero side-effects on source/neighbor placements.
     */
    public function testNestedCopy(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $extraSchemas = [
            'core.section-group' => [
                'key' => 'core.section-group',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['main'],
                'childSlots' => ['items'],
                'allowedVariants' => ['default'],
                'fields' => [
                    'heading' => ['type' => 'text', 'max' => 120, 'required' => true],
                    'rows' => ['type' => 'list', 'itemKey' => 'itemKey'],
                ],
            ],
            'core.card-item' => [
                'key' => 'core.card-item',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['items'],
                'allowedVariants' => ['default'],
                'fields' => [
                    'limit' => ['type' => 'integer', 'min' => 1, 'max' => 12, 'default' => 2],
                    'label' => ['type' => 'text', 'max' => 120, 'required' => true],
                ],
            ],
        ];

        $sharedW1 = ['weekly' => ['revision' => 'w1', 'values' => ['limit' => 6]]];
        $sharedW2 = ['weekly' => ['revision' => 'w2', 'values' => ['limit' => 8]]];

        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);
        $mapper = new PageDraftMapper($this->registry, extraBlockSchemas: $extraSchemas, sharedSections: $sharedW1);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);

        $initial = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->siteA, 'delivery', 'ru'),
            version: 0,
            baseRevision: null,
            body: new PageBody(null, 'delivery', ['title' => 'Nested', 'index' => true], [
                'main' => new Slot('main', [
                    new Placement(
                        instance: 'grp-1',
                        type: 'core.section-group',
                        schemaVersion: 1,
                        variant: 'default',
                        preset: 'weekly',
                        overrides: [
                            'heading' => 'Группа',
                            'rows' => [
                                ['itemKey' => 'row-a', 'title' => 'Первая'],
                                ['itemKey' => 'row-b', 'title' => 'Вторая'],
                            ],
                        ],
                        slots: [
                            'items' => new Slot('items', [
                                new Placement(
                                    instance: 'child-1',
                                    type: 'core.card-item',
                                    schemaVersion: 1,
                                    variant: 'default',
                                    preset: 'weekly',
                                    overrides: ['label' => 'Карточка 1'],
                                ),
                            ]),
                        ],
                    ),
                ]),
            ]),
        );

        $this->asStaffA(function () use ($saver, $mapper, $rows, $initial, $sharedW1, $sharedW2): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            $saver->handle(
                $this->siteA,
                $viewer,
                new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'nested-seed-1', []),
                initialDocument: $initial,
                sharedSections: $sharedW1,
            );
            $d1 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d1);

            // 1. Copy grp-1 via FormState -> fresh IDs for parent AND nested child, preset link kept!
            $form = $mapper->toForm($this->siteA, $viewer, $d1, sharedSectionsOverride: $sharedW1);
            $slots = $form->slots;
            $slots['main'][] = ['action' => 'copy', 'sourceInstance' => 'grp-1'];
            $copyPatch = $mapper->patch($this->siteA, $viewer, $form->withSlots($slots), $d1, 'nested-copy-2', $sharedW1);
            $r2 = $saver->handle($this->siteA, $viewer, $copyPatch, sharedSections: $sharedW1);
            self::assertSame(2, $r2->version);

            $d2 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d2);
            /** @var PageBody $body2 */
            $body2 = $d2->body;
            $main2 = $body2->slots['main']->placements;
            self::assertCount(2, $main2);
            $orig = $main2[0];
            $copy = $main2[1];

            self::assertSame('grp-1', $orig->instance);
            self::assertNotSame('grp-1', $copy->instance);
            self::assertSame('weekly', $copy->preset, 'Linked copy keeps preset until explicit detach');
            self::assertSame('grp-1', $copy->origin['copiedFrom'] ?? null);

            $origChild = $orig->slots['items']->placements[0];
            $copyChild = $copy->slots['items']->placements[0];
            self::assertSame('child-1', $origChild->instance);
            self::assertNotSame('child-1', $copyChild->instance, 'Nested child MUST receive fresh unique ID');
            self::assertNotSame($copy->instance, $copyChild->instance);

            // 2. Reorder repeating rows on copy ONLY -> itemKey preserved, neighbor/original untouched!
            $reorderedRows = [
                ['itemKey' => 'row-b', 'title' => 'Вторая'],
                ['itemKey' => 'row-a', 'title' => 'Первая'],
            ];
            $r3 = $saver->handle(
                $this->siteA,
                $viewer,
                new DraftPatch('delivery', 'ru', 2, 'b1-studio-1', 'nested-reorder-3', [
                    ['op' => 'set_field', 'instance' => $copy->instance, 'fieldId' => 'rows', 'value' => $reorderedRows],
                ]),
                sharedSections: $sharedW1,
            );
            self::assertSame(3, $r3->version);

            $d3 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d3);
            /** @var PageBody $body3 */
            $body3 = $d3->body;
            self::assertSame(['row-a', 'row-b'], array_column($body3->slots['main']->placements[0]->overrides['rows'], 'itemKey'));
            self::assertSame(['row-b', 'row-a'], array_column($body3->slots['main']->placements[1]->overrides['rows'], 'itemKey'));

            // 3. Explicit detach on copy's child (at w1=6) -> materializes limit=6, removes preset, keeps 6 even after w2=8!
            $d3Form = $mapper->toForm($this->siteA, $viewer, $d3, sharedSectionsOverride: $sharedW1);
            $detachPatch = new DraftPatch('delivery', 'ru', 3, 'b1-studio-1', 'nested-detach-4', [
                [
                    'op' => 'detach',
                    'slot' => 'items',
                    'instance' => $copyChild->instance,
                    'expectedSectionVersion' => 'w1',
                    'materializedOverrides' => ['label' => 'Карточка 1', 'limit' => 6],
                    'origin' => ['detachedFrom' => 'weekly', 'sourceRevision' => 'w1'],
                ],
            ]);
            $r4 = $saver->handle($this->siteA, $viewer, $detachPatch, sharedSections: $sharedW1);
            self::assertSame(4, $r4->version);

            $d4 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d4);
            /** @var PageBody $body4 */
            $body4 = $d4->body;
            $detachedChild = $body4->slots['main']->placements[1]->slots['items']->placements[0];
            self::assertNull($detachedChild->preset);
            self::assertSame(6, $detachedChild->overrides['limit']);
            self::assertSame('weekly', $detachedChild->origin['detachedFrom'] ?? null);

            // Resolve both original child (still linked -> becomes 8 under w2) and detached copy child (stays 6!).
            $resolve = new ResolveField();
            $acceptsLimit = static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12;
            $origUnderW2 = $resolve->handle('limit', ['local' => $origChild->overrides, 'shared' => $sharedW2['weekly']['values']], $acceptsLimit);
            $detachedUnderW2 = $resolve->handle('limit', ['local' => $detachedChild->overrides, 'shared' => []], $acceptsLimit);
            self::assertSame(8, $origUnderW2['value']);
            self::assertSame(6, $detachedUnderW2['value']);
        });
    }

    /**
     * LateSave:
     * Save d6 -> d7 with key k7; replay exact (k7, inputHash) -> returns d7 (replayed=true, NO d8);
     * reuse k7 with DIFFERENT payload -> 409 idempotency_conflict;
     * second tab sends stale d6 edit -> 409 stale_draft matching stale-draft.json, d7 untouched in fresh PG connection!
     * Also tests EditPage serialized save on network timeout (unknown(k) -> retry) preserving subsequent local edits.
     */
    public function testLateSave(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $store = new PreviewTicketStore();
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);

        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($saver, $rows, $mapper, $issuer, $selector, $docR8): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            // Advance draft to d6 (matching J3 timeline d6 -> d7)
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'k1', []), initialDocument: $docR8);
            for ($v = 1; $v < 6; $v++) {
                $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', $v, 'b1-studio-1', 'k'.($v + 1), [
                    ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => "Заголовок v{$v}"],
                ]));
            }

            // Tab 1 saves d6 -> d7 resetting front-7.limit with operationKey=k7
            $cmdReset = json_decode(
                (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/commands/reset-limit.json'),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            $patchTab1 = DraftPatch::fromCommand($cmdReset, 'k7', 'ru');
            $r7 = $saver->handle($this->siteA, $viewer, $patchTab1);
            self::assertSame(7, $r7->version);
            self::assertSame('d7', $r7->versionLabel());
            self::assertFalse($r7->replayed);

            // Exact replay of k7 (network retry after lost response) -> returns SAME d7 (replayed=true, NO d8!)
            $replay = $saver->handle($this->siteA, $viewer, $patchTab1);
            self::assertSame(7, $replay->version);
            self::assertTrue($replay->replayed);
            self::assertSame($r7->documentHash, $replay->documentHash);

            // Same operationKey k7 with DIFFERENT payload -> 409 idempotency_conflict
            $beforeConflict = $this->dbSnapshot();
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 6, 'b1-studio-1', 'k7', [
                    ['op' => 'set_field', 'instance' => 'front-7', 'fieldId' => 'limit', 'value' => 9],
                ]));
                self::fail('Expected 409 idempotency_conflict');
            } catch (ContentException $e) {
                self::assertSame('idempotency_conflict', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
            self::assertSame($beforeConflict, $this->dbSnapshot());

            // Tab 2 sends different edit against stale d6 -> 409 stale_draft matching stale-draft.json!
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 6, 'b1-studio-1', 'k8-tab2', [
                    ['op' => 'set_field', 'instance' => 'front-7', 'fieldId' => 'limit', 'value' => 10],
                ]));
                self::fail('Expected 409 stale_draft');
            } catch (ContentException $e) {
                self::assertSame('stale_draft', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
                $problem = $e->toProblem('req1');
                $expectedProblem = json_decode(
                    (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/expected/stale-draft.json'),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
                self::assertSame($expectedProblem, $problem);
            }
            self::assertSame($beforeConflict, $this->dbSnapshot());

            // Verify in fresh PG connection (distinct PID) that d7 is intact and front-7.limit remains unset!
            $freshRows = $this->readRowsInFreshConnection('cms_drafts', [
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'node_id' => 'delivery',
                'locale' => 'ru',
            ]);
            self::assertSame(7, (int) $freshRows[0]['version']);
            $freshDoc = json_decode((string) $freshRows[0]['document'], true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('limit', $freshDoc['slots']['main'][1]['overrides']);

            // EditPage serialized save: network drop after write (unknown(k9)) + subsequent local edit preserved on retry!
            $panel = new EditPage($rows, $mapper, $saver, $issuer, $selector);
            $panel->configureContext('tab-1', 'agency', 's1');
            $panel->mount('delivery', 'ru');
            $panel->setLocalField('intro-2', 'heading', 'После обрыва сети');
            app()->instance(\FlexCMS\Content\Contracts\SaveTransportHook::class, new class implements \FlexCMS\Content\Contracts\SaveTransportHook {
                public function shouldDropAfterWrite(SiteScope $scope, \FlexCMS\Content\Editing\DraftPatch $patch, \FlexCMS\Content\Editing\DraftReceipt $receipt): bool
                {
                    return true;
                }
            });
            try {
                $panel->save('k9-drop');
            } finally {
                app()->forgetInstance(\FlexCMS\Content\Contracts\SaveTransportHook::class);
                app()->singleton(\FlexCMS\Content\Contracts\SaveTransportHook::class, \FlexCMS\Content\Editing\NoopSaveTransportHook::class);
            }
            self::assertSame('unknown', $panel->status);
            self::assertTrue($panel->hasUnsavedChanges);

            // User keeps typing while status is unknown -> queued locally!
            $panel->setLocalField('intro-2', 'text', 'Локальная правка поверх ответа');
            // Retry replays exact same k9-drop (replayed=true, version stays d8) AND re-applies queued text edit!
            $panel->save();
            self::assertSame(8, $panel->lastReceipt?->version);
            self::assertTrue($panel->lastReceipt?->replayed);
            self::assertSame('changed', $panel->status);
            self::assertTrue($panel->hasUnsavedChanges);
            self::assertSame('Локальная правка поверх ответа', $panel->form?->slots['main'][0]['fields']['text']['value']);
        });

        $this->assertCleanScopeTickets();
    }

    /**
     * LostRole:
     * Open form & preview, revoke editor role (committed & observed on fresh PG backend PID),
     * then attempt SaveDraft, SealRevision, IssuePreview, and ResolveSelection -> 403 forbidden,
     * DB document unchanged, old preview marker cannot authorize writes, and editor cannot publish (403).
     */
    public function testLostRole(): void
    {
        $this->seedStandardNodes($this->siteA);
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $sealer = new SealRevision($rows, $validator);
        $store = new PreviewTicketStore();
        $issuer = new IssuePreview($rows, $this->registry, $store);
        $selector = new ResolveSelection($store, $rows, $this->registry);

        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);
        $ticketToken = '';
        $marker = '';

        // 1. Editor saves d1 and opens preview while role is active.
        $this->asStaffA(function () use ($saver, $issuer, $docR8, &$ticketToken, &$marker): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);
            $r1 = $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'lost-role-seed', []), initialDocument: $docR8);
            self::assertSame(1, $r1->version);

            $ticket = $issuer->handle($this->siteA, $viewer, new DraftVersion('delivery', 'ru', 1, 'agency', 's1'), 'sess-lost');
            $ticketToken = $ticket->token;
            $marker = $ticket->opaqueMarkers[0];
        });

        // 2. Revoke editor role in a transaction and verify COMMIT in a fresh PG connection (distinct PID).
        $writerPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::transaction(function (): void {
            app(RoleAdministration::class)->unassign($this->editorRoleId, $this->editorA);
        });
        DB::purge('pgsql');
        $readerPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writerPid, $readerPid);
        self::assertFalse(
            DB::table('aut_role_assignments')->where('role_id', $this->editorRoleId)->where('principal_id', self::EDITOR)->exists(),
        );

        // 3. After revocation: SaveDraft, SealRevision, IssuePreview, and ResolveSelection (with old marker!) ALL fail 403!
        $before = $this->dbSnapshot();
        $this->asStaffA(function () use ($saver, $sealer, $issuer, $selector, $ticketToken, $marker): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            foreach ([
                'SaveDraft' => fn () => $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 1, 'b1-studio-1', 'after-revoke-1', [
                    ['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Forbidden write'],
                ])),
                'SealRevision' => fn () => $sealer->handle($this->siteA, $viewer, new SealRequest('delivery', 'ru', expectedDraftVersion: 1)),
                'IssuePreview' => fn () => $issuer->handle($this->siteA, $viewer, new DraftVersion('delivery', 'ru', 1, 'agency', 's1'), 'sess-lost'),
                'ResolveSelection' => fn () => $selector->handle($this->siteA, $viewer, new PreviewSelection($ticketToken, $marker, 'sess-lost')),
            ] as $label => $probe) {
                try {
                    $probe();
                    self::fail("Expected 403 forbidden for {$label} after role revocation");
                } catch (ContentException $e) {
                    self::assertSame('forbidden', $e->errorCode, $label);
                    self::assertSame(403, $e->httpStatus, $label);
                }
            }
        });
        self::assertSame($before, $this->dbSnapshot());
        $this->assertCleanScopeTickets();
    }

    /**
     * T09-R1-04: Recursive FormState round-trip (nested child edit), insert between A and B,
     * copy at chosen position, and reorder [A, hidden-9, B] -> [B, hidden-9, A] keeping hidden position!
     */
    public function testR2RecursivePatchInsertPositionAndHiddenReorderPosition(): void
    {
        $this->seedStandardNodes($this->siteA);
        $extraSchemas = [
            'core.group' => [
                'key' => 'core.group',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['main'],
                'childSlots' => ['items'],
                'allowedVariants' => ['default'],
                'fields' => ['heading' => ['type' => 'text', 'max' => 120, 'required' => true]],
            ],
            'core.card' => [
                'key' => 'core.card',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['items'],
                'allowedVariants' => ['default'],
                'fields' => [
                    'label' => ['type' => 'text', 'max' => 120, 'required' => true],
                    'limit' => ['type' => 'integer', 'min' => 1, 'max' => 12, 'required' => false, 'default' => 2],
                ],
            ],
        ];

        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);
        $mapper = new PageDraftMapper($this->registry, extraBlockSchemas: $extraSchemas);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);

        $initial = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->siteA, 'delivery', 'ru'),
            version: 0,
            baseRevision: null,
            body: new PageBody(null, 'delivery', [], [
                'main' => new Slot('main', [
                    new Placement('blk-a', 'core.text-media', 1, 'default', null, ['heading' => 'A', 'text' => 'TA']),
                    new Placement('hidden-9', 'core.text-media', 1, 'default', null, ['heading' => 'Hidden', 'text' => 'TH']),
                    new Placement('blk-b', 'core.text-media', 1, 'default', null, ['heading' => 'B', 'text' => 'TB']),
                    new Placement('grp-1', 'core.group', 1, 'default', null, ['heading' => 'Group'], [
                        'items' => new Slot('items', [
                            new Placement('child-1', 'core.card', 1, 'default', null, ['label' => 'Old label']),
                        ]),
                    ]),
                ]),
            ]),
        );

        $this->asStaffA(function () use ($saver, $mapper, $rows, $initial): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-04-seed', []), initialDocument: $initial);

            // 1. Recursive edit of grp-1 -> items -> child-1.label via toForm -> patch -> SaveDraft!
            $d1 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d1);
            $form1 = $mapper->toForm($this->siteA, $viewer, $d1, hiddenInstances: ['hidden-9']);
            $slots1 = $form1->slots;
            // Visible items are [blk-a, blk-b, grp-1]
            self::assertSame(['blk-a', 'blk-b', 'grp-1'], array_column($slots1['main'], 'instance'));
            $slots1['main'][2]['slots']['items'][0]['fields']['label']['value'] = 'Updated nested label';
            $slots1['main'][2]['slots']['items'][0]['fields']['label']['mode'] = 'local';
            $slots1['main'][2]['slots']['items'][0]['fields']['label']['dirty'] = true;

            $patch1 = $mapper->patch($this->siteA, $viewer, $form1->withSlots($slots1), $d1, 'r1-04-nested');
            $saver->handle($this->siteA, $viewer, $patch1);
            $d2 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertSame('Updated nested label', $d2?->body->slots['main']->placements[3]->slots['items']->placements[0]->overrides['label']);

            // 2. Reorder visible [blk-a, blk-b, grp-1] -> [blk-b, blk-a, grp-1]: hidden-9 MUST remain at index 1!
            $form2 = $mapper->toForm($this->siteA, $viewer, $d2, hiddenInstances: ['hidden-9']);
            $slots2 = $form2->slots;
            [$a, $b, $g] = $slots2['main'];
            $slots2['main'] = [$b, $a, $g];
            $patch2 = $mapper->patch($this->siteA, $viewer, $form2->withSlots($slots2), $d2, 'r1-04-reorder');
            $saver->handle($this->siteA, $viewer, $patch2);

            $d3 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertSame(
                ['blk-b', 'hidden-9', 'blk-a', 'grp-1'],
                array_map(static fn (Placement $p): string => $p->instance, $d3?->body->slots['main']->placements ?? []),
                'Hidden block hidden-9 MUST preserve its exact index (1) when visible neighbors reorder',
            );

            // 3. Insert new block BETWEEN blk-b and blk-a (keeping their relative order)!
            $form3 = $mapper->toForm($this->siteA, $viewer, $d3, hiddenInstances: ['hidden-9']);
            $slots3 = $form3->slots;
            $newBlock = [
                'action' => 'add',
                'type' => 'core.text-media',
                'variant' => 'default',
                'fields' => [
                    'heading' => ['mode' => 'local', 'value' => 'Middle', 'dirty' => true],
                    'text' => ['mode' => 'local', 'value' => 'Between B and A', 'dirty' => true],
                ],
            ];
            array_splice($slots3['main'], 1, 0, [$newBlock]);
            $patch3 = $mapper->patch($this->siteA, $viewer, $form3->withSlots($slots3), $d3, 'r1-04-insert-middle');
            $saver->handle($this->siteA, $viewer, $patch3);

            $d4 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            $ids4 = array_map(static fn (Placement $p): string => $p->instance, $d4?->body->slots['main']->placements ?? []);
            self::assertCount(5, $ids4);
            self::assertSame('blk-b', $ids4[0]);
            self::assertStringStartsWith('core-text-media-', $ids4[1], 'Inserted block MUST occupy position right after blk-b, NOT appended to tail');
            self::assertSame('hidden-9', $ids4[2]);
            self::assertSame('blk-a', $ids4[3]);
            self::assertSame('grp-1', $ids4[4]);
        });
    }

    /**
     * T09-R1-05: front-7.limit=4 (local) + 2 (locked in code).
     * Editing sibling intro-2.heading succeeds (200) and keeps hidden local 4 intact;
     * attempting to change locked front-7.limit fails with 403 field_locked!
     */
    public function testR2LockedFieldAllowsSiblingEditAndPreservesHiddenLocalOverride(): void
    {
        $this->seedStandardNodes($this->siteA);
        $locked = ['front-7' => ['limit' => 2]];
        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry);
        $mapper = new PageDraftMapper($this->registry, lockedValuesByInstance: $locked);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);
        $docR8 = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, draftVersion: 0);

        $this->asStaffA(function () use ($saver, $mapper, $rows, $docR8, $locked): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);
            $saver->handle($this->siteA, $viewer, new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'r1-05-seed', []), initialDocument: $docR8, lockedValuesByInstance: $locked);
            $d1 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertNotNull($d1);

            $form = $mapper->toForm($this->siteA, $viewer, $d1, lockedOverride: $locked);
            // Form shows effective locked value 2, dirty=false
            self::assertSame(2, $form->slots['main'][1]['fields']['limit']['value']);
            self::assertFalse($form->slots['main'][1]['fields']['limit']['dirty']);

            // Edit ONLY sibling intro-2.heading -> MUST succeed and preserve hidden local limit=4!
            $slots = $form->slots;
            $slots['main'][0]['fields']['heading']['value'] = 'Новый заголовок при locked limit';
            $slots['main'][0]['fields']['heading']['dirty'] = true;
            $patch = $mapper->patch($this->siteA, $viewer, $form->withSlots($slots), $d1, 'r1-05-sibling', lockedOverride: $locked);
            $r2 = $saver->handle($this->siteA, $viewer, $patch, lockedValuesByInstance: $locked);
            self::assertSame(2, $r2->version);

            $d2 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertSame('Новый заголовок при locked limit', $d2?->body->slots['main']->placements[0]->overrides['heading']);
            self::assertSame(4, $d2?->body->slots['main']->placements[1]->overrides['limit'], 'Hidden local 4 MUST survive sibling edit');

            // Removing lock makes local 4 effective again!
            $resolver = new ResolveField();
            $unlocked = $resolver->handle('limit', ['local' => $d2->body->slots['main']->placements[1]->overrides], static fn (mixed $v): bool => is_int($v));
            self::assertSame(4, $unlocked['value']);
            self::assertSame('local', $unlocked['source']);

            // Attempting to actually modify locked front-7.limit -> 403 field_locked!
            $form2 = $mapper->toForm($this->siteA, $viewer, $d2, lockedOverride: $locked);
            $slotsBad = $form2->slots;
            $slotsBad['main'][1]['fields']['limit']['value'] = 7;
            $slotsBad['main'][1]['fields']['limit']['dirty'] = true;
            try {
                $mapper->patch($this->siteA, $viewer, $form2->withSlots($slotsBad), $d2, 'r1-05-locked-edit', lockedOverride: $locked);
                self::fail('Expected 403 field_locked when editing locked front-7.limit');
            } catch (ContentException $e) {
                self::assertSame('field_locked', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }
        });
    }

    /**
     * T09-R1-07 + T09-R1-08:
     * - R1-07: detach with stale expectedSectionVersion=w1 after weekly->w2 returns 409 stale_section;
     *   detach without version returns 422 missing_section_version; valid detach materializes values on server.
     * - R1-08: shared section {limit: 6, badge: "x"} edited by old form knowing only limit=8 -> result {limit: 8, badge: "x"}.
     */
    public function testR2DetachServerVerificationAndSparseSectionUpdate(): void
    {
        $this->seedStandardNodes($this->siteA);
        $extraSchemas = [
            'core.badge-section' => [
                'key' => 'core.badge-section',
                'owner' => 'flexcms/content',
                'schemaVersion' => 1,
                'allowedSlots' => ['main'],
                'allowedVariants' => ['default'],
                'fields' => [
                    'badge' => ['type' => 'text', 'max' => 64, 'required' => false],
                ],
            ],
        ];

        $rows = new DocumentRows();
        $validator = new ValidateDocument($this->registry, extraBlockSchemas: $extraSchemas);
        $mapper = new PageDraftMapper($this->registry, extraBlockSchemas: $extraSchemas);
        $saver = new SaveDraft($rows, $validator, $mapper, $this->registry);

        $docPromo = $this->loadFixtureDocument($this->siteA, 'promo-r2.json', NodeKind::Page, draftVersion: 0);
        $sharedW1 = ['weekly' => ['revision' => 'w1', 'values' => ['limit' => 6]]];
        $sharedW2 = ['weekly' => ['revision' => 'w2', 'values' => ['limit' => 8]]];

        $this->asStaffA(function () use ($saver, $mapper, $rows, $docPromo, $sharedW1, $sharedW2): void {
            $viewer = app(\FlexCMS\Sites\Viewer::class);

            // Seed promo (front-9 linked to weekly, no local limit)
            $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 0, 'b1-studio-1', 'r1-07-seed', []), initialDocument: $docPromo, sharedSections: $sharedW1);
            $beforeDetach = $this->dbSnapshot();

            // 1. Detach without expectedSectionVersion -> 422 missing_section_version
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 1, 'b1-studio-1', 'r1-07-no-ver', [
                    ['op' => 'detach', 'slot' => 'main', 'instance' => 'promo-2'],
                ]), sharedSections: $sharedW2);
                self::fail('Expected 422 missing_section_version');
            } catch (ContentException $e) {
                self::assertSame('missing_section_version', $e->errorCode);
                self::assertSame(422, $e->httpStatus);
            }

            // 2. Detach prepared at w1 when server section is now w2 -> 409 stale_section!
            try {
                $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 1, 'b1-studio-1', 'r1-07-stale', [
                    ['op' => 'detach', 'slot' => 'main', 'instance' => 'promo-2', 'expectedSectionVersion' => 'w1'],
                ]), sharedSections: $sharedW2);
                self::fail('Expected 409 stale_section when weekly changed w1->w2');
            } catch (ContentException $e) {
                self::assertSame('stale_section', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
            }
            self::assertSame($beforeDetach, $this->dbSnapshot());

            // 3. Valid detach at w2 (even with forged client materializedOverrides=1!) -> server materializes w2 value 8!
            $r2 = $saver->handle($this->siteA, $viewer, new DraftPatch('promo', 'ru', 1, 'b1-studio-1', 'r1-07-ok', [
                [
                    'op' => 'detach',
                    'slot' => 'main',
                    'instance' => 'promo-2',
                    'expectedSectionVersion' => 'w2',
                    'materializedOverrides' => ['limit' => 1],
                    'origin' => ['detachedFrom' => 'forged', 'sourceRevision' => 'w0'],
                ],
            ]), sharedSections: $sharedW2);
            self::assertSame(2, $r2->version);
            $d2 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'promo', 'ru'));
            $detached = $d2?->body->slots['main']->placements[0];
            self::assertNull($detached?->preset);
            self::assertSame(8, $detached?->overrides['limit'], 'Server MUST materialize w2 limit=8, ignoring forged client overrides');
            self::assertSame(['detachedFrom' => 'weekly', 'sourceRevision' => 'w2'], $detached?->origin);

            // 4. T09-R1-08: Shared section {limit: 6, badge: "x"}, old form knows ONLY limit and updates limit=8 -> {limit: 8, badge: "x"}!
            $docWeekly = new DraftDocument(
                1,
                1,
                NodeKind::Section,
                new DocumentKey($this->siteA, 'weekly', 'ru'),
                0,
                null,
                new SectionBody(['limit' => 6, 'badge' => 'x']),
            );
            $saver->handle($this->siteA, $viewer, new DraftPatch('weekly', 'ru', 0, 'b1-studio-1', 'r1-08-seed', []), initialDocument: $docWeekly);
            $w1 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'weekly', 'ru'));
            self::assertNotNull($w1);

            $oldForm = $mapper->toForm($this->siteA, $viewer, $w1, visibleFieldsByBlock: ['section' => ['limit']]);
            self::assertSame(['limit' => 6], $oldForm->sectionValues);
            $editedForm = $oldForm->withSectionValues(['limit' => 8]);
            $secPatch = $mapper->patch($this->siteA, $viewer, $editedForm, $w1, 'r1-08-sparse');
            self::assertSame([['op' => 'set_section_field', 'fieldId' => 'limit', 'value' => 8]], $secPatch->operations);

            $saver->handle($this->siteA, $viewer, $secPatch);
            $w2 = $rows->readDraft($this->siteA, new DocumentKey($this->siteA, 'weekly', 'ru'));
            self::assertSame(['badge' => 'x', 'limit' => 8], $w2?->body->values, 'Untouched section field badge MUST survive old form save');
        });
    }
}
