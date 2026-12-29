<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\CompareImpact;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;

final class ImpactNoHistoricalLeakTest extends PublicationTestCase
{
    public function test_cte_impact_for_release_2_excludes_reference_removed_in_r2(): void
    {
        $ctx = $this->makeContext();

        // Revision 1 references section 'weekly'
        $docR1 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'seo' => ['title' => 'Доставка', 'index' => true],
            'slots' => [
                'main' => [
                    [
                        'instance' => 'weekly-ref-1',
                        'type' => 'core.section-ref',
                        'schemaVersion' => 1,
                        'ref' => ['kind' => 'section', 'target' => 'weekly'],
                    ],
                ],
            ],
        ];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $docR1, 'op-r1');
        self::assertSame(1, $r1['referenceCount']);

        // Publish release_no = 1
        $rel1 = $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $docR1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'pub-rel-1');
        self::assertSame(1, $rel1->releaseNo);

        // Revision 2 removes the 'weekly' reference
        $docR2 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'seo' => ['title' => 'Доставка', 'index' => true],
            'slots' => ['main' => []],
        ];
        $r2 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $docR2, 'op-r2');
        self::assertSame(0, $r2['referenceCount']);

        $compare = new CompareImpact($this->noopDocumentRepo(), new CollectReferences);

        // Impact for release_no = 1 sees weekly ref
        $impactR1 = $compare->analyzeRelease(
            ctx: $ctx,
            beforeDocs: [],
            afterDocs: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $docR1, 'kind' => 'page', 'slug' => 'delivery']],
            ],
            targetKind: 'section',
            target: 'weekly',
            verifyMultiset: true,
            connection: $this->conn(),
            baseReleaseNo: null,
        );
        self::assertCount(1, $impactR1->incomingReferences);

        // Impact for release_no = 2 MUST NOT leak r1's historical reference!
        $impactR2 = $compare->analyzeRelease(
            ctx: $ctx,
            beforeDocs: [],
            afterDocs: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r2['revision'], 'document' => $docR2, 'kind' => 'page', 'slug' => 'delivery']],
            ],
            targetKind: 'section',
            target: 'weekly',
            verifyMultiset: true,
            connection: $this->conn(),
            baseReleaseNo: 1,
        );
        self::assertSame([], $impactR2->incomingReferences, 'Historical r1 reference leaked into release_no = 2 impact.');
        self::assertSame(0, $impactR2->sectionImpacts['weekly']['linkedOccurrences']);
    }

    public function test_corrupt_cms_references_multiset_blocks_publish_before_head_switch(): void
    {
        $ctx = $this->makeContext();
        $docR1 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'slots' => [
                'main' => [
                    [
                        'instance' => 'weekly-ref-1',
                        'type' => 'core.section-ref',
                        'schemaVersion' => 1,
                        'ref' => ['kind' => 'section', 'target' => 'weekly'],
                    ],
                ],
            ],
        ];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $docR1, 'op-corrupt-1');
        self::assertSame(1, $r1['referenceCount']);

        // Corrupt index by deleting 1 row from cms_references
        $this->conn()->table('cms_references')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('document_id', self::DOC_DELIVERY)
            ->delete();

        try {
            $this->publishDocs($ctx, 1, null, [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $docR1, 'kind' => 'page', 'slug' => 'delivery']],
            ], 'pub-corrupt-1');
            self::fail('Expected reference_index_mismatch.');
        } catch (PublicationException $e) {
            self::assertSame('reference_index_mismatch', $e->errorCode);
        }

        // Head must remain untouched
        self::assertNull($this->makeResolver()->handle($ctx, null, new PageRequest('/delivery', 'shop.test'))->releaseNo);
    }

    public function test_j03_shared_section_inheritance_progression_4_6_to_4_8_to_8_8(): void
    {
        $resolveField = new ResolveField;
        $accepts = static fn (mixed $v): bool => $v === null || (is_int($v) && $v >= 1 && $v <= 24);

        // Step 1: weekly = 6; page A overrides locally to 4; page B inherits 6 -> 4/6
        $weeklyV1 = EffectiveValuesResolver::resolveSectionsForLocale(['weekly' => ['limit' => 6]]);
        $pageA = EffectiveValuesResolver::resolveFieldValue($resolveField, 'core.grid', 'limit', ['limit' => 4], $weeklyV1['weekly']['values'], [], [], $accepts);
        $pageB = EffectiveValuesResolver::resolveFieldValue($resolveField, 'core.grid', 'limit', [], $weeklyV1['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageA['present']);
        self::assertSame(4, $pageA['value']);
        self::assertSame('local', $pageA['source']);
        self::assertTrue($pageB['present']);
        self::assertSame(6, $pageB['value']);
        self::assertSame('shared', $pageB['source']);

        // Step 2: weekly updated to 8; page A stays 4, page B becomes 8 -> 4/8
        $weeklyV2 = EffectiveValuesResolver::resolveSectionsForLocale(['weekly' => ['limit' => 8]]);
        $pageA2 = EffectiveValuesResolver::resolveFieldValue($resolveField, 'core.grid', 'limit', ['limit' => 4], $weeklyV2['weekly']['values'], [], [], $accepts);
        $pageB2 = EffectiveValuesResolver::resolveFieldValue($resolveField, 'core.grid', 'limit', [], $weeklyV2['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageA2['present']);
        self::assertSame(4, $pageA2['value']);
        self::assertSame('local', $pageA2['source']);
        self::assertTrue($pageB2['present']);
        self::assertSame(8, $pageB2['value']);
        self::assertSame('shared', $pageB2['source']);

        // Explicit null override is distinct from reset and stays null (does not fall through to 8)
        $pageANull = EffectiveValuesResolver::resolveFieldValue($resolveField, 'core.grid', 'limit', ['limit' => null], $weeklyV2['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageANull['present']);
        self::assertNull($pageANull['value']);
        self::assertSame('local', $pageANull['source']);

        // Step 3: explain shows ladder + reset result; operation = reset removes local key -> 8/8
        $origin = $resolveField->explain('limit', ['local' => ['limit' => 4], 'shared' => $weeklyV2['weekly']['values'], 'schema' => ['limit' => 12]], $accepts);
        self::assertTrue($origin->hasLocalOverride);
        self::assertSame(4, $origin->value);
        self::assertSame(8, $origin->afterReset['value'] ?? null);
        self::assertSame('shared', $origin->afterReset['source'] ?? null);

        $localAfterReset = ['limit' => 4];
        unset($localAfterReset['limit']);
        $pageA3 = EffectiveValuesResolver::resolveFieldValue($resolveField, 'core.grid', 'limit', $localAfterReset, $weeklyV2['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageA3['present']);
        self::assertSame(8, $pageA3['value']);
        self::assertSame('shared', $pageA3['source']);
        self::assertSame(8, $pageB2['value']);
    }
}
