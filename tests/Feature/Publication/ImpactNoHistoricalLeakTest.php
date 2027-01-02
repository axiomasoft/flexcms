<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Editing\ResolveField;
use Flex\Content\Exceptions\ContentException;
use Flex\Publication\CompareImpact;
use Flex\Publication\Data\BeforeAfter;
use Flex\Publication\Data\ImpactReport;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Illuminate\Support\Str;

final class ImpactNoHistoricalLeakTest extends PublicationTestCase
{
    public function test_cte_impact_for_release_2_excludes_reference_removed_in_r2(): void
    {
        $ctx = $this->makeContext();

        $section = $this->createAndSeal($ctx, self::DOC_WEEKLY, 'weekly', NodeKind::Section, 'weekly', 'Weekly', [
            'format' => 1, 'schemaVersion' => 1, 'values' => ['title' => 'Weekly'],
        ], 'op-weekly');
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

        $rows = $this->makeDocumentRepository();
        $compare = new CompareImpact($rows, new CollectReferences);
        $impact = fn (int $revision, ?int $base): ImpactReport => $compare->handle($ctx, $this->makePrincipal(), new BeforeAfter(
            baseGeneration: $base,
            beforeRevisions: [],
            afterRevisions: [
                self::DOC_DELIVERY => ['ru' => $rows->read($ctx, new RevisionKey(new DocumentKey($ctx, self::DOC_DELIVERY, 'ru'), $revision))],
                'weekly' => ['ru' => $rows->read($ctx, new RevisionKey(new DocumentKey($ctx, 'weekly', 'ru'), $section['revision']))],
            ],
        ));

        $first = $impact($r1['revision'], null);
        self::assertSame([1, 1], [$first->srcEdgeCount, $first->idxEdgeCount]);

        // The second release must not see the reference of the superseded revision.
        $second = $impact($r2['revision'], 1);
        self::assertSame([0, 0], [$second->srcEdgeCount, $second->idxEdgeCount]);
    }

    public function test_a_batch_keeps_the_shape_scope_and_errors_of_a_single_read(): void
    {
        $ctx = $this->makeContext();
        $body = ['slots' => ['main' => []]];
        $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', ['slug' => 'delivery'] + $body, 'one');
        $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', ['slug' => 'moved'] + $body, 'two');
        $this->createAndSeal($ctx, self::DOC_PROMO, '2027', NodeKind::Page, 'promo', 'Promo', ['slug' => 'promo'] + $body, 'promo');
        $rows = $this->makeDocumentRepository();
        $read = static fn (string $node, int $revision): Revision => $rows->read($ctx, new RevisionKey(new DocumentKey($ctx, $node, 'ru'), $revision));

        // A numeric handle becomes an integer array key. A handle and the UUID may name one document.
        $year = Str::after('year-2027', 'year-');
        $many = $rows->readMany($ctx, [$year => ['ru' => 1], 'delivery' => ['ru' => 1], self::DOC_DELIVERY => ['ru' => 2]]);
        self::assertSame([2027, 'delivery', self::DOC_DELIVERY], array_keys($many));
        self::assertEquals($read('2027', 1), $many[$year]['ru']);
        self::assertEquals($read('delivery', 1), $many['delivery']['ru']);
        self::assertEquals($read(self::DOC_DELIVERY, 2), $many[self::DOC_DELIVERY]['ru']);
        self::assertSame([], $rows->readMany($ctx, []));

        $foreign = $this->makeContext(siteId: '01950000-0000-7000-8000-000000000101');
        foreach ([[$ctx, 'missing', 1], [$ctx, 'delivery', 3], [$foreign, 'delivery', 1]] as [$scope, $node, $revision]) {
            $messages = [];
            foreach ([
                static fn (): Revision => $rows->read($scope, new RevisionKey(new DocumentKey($scope, $node, 'ru'), $revision)),
                static fn (): array => $rows->readMany($scope, [$node => ['ru' => $revision]]),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('A missing revision must fail.');
                } catch (ContentException $error) {
                    $messages[] = [$error->errorCode, $error->httpStatus, $error->getMessage()];
                }
            }
            self::assertSame($messages[0], $messages[1]);
        }

        $this->conn()->table('cms_revisions')->where('document_id', self::DOC_PROMO)->update(['document_hash' => str_repeat('0', 64)]);
        $this->expectExceptionMessage('Stored revision document_hash mismatch.');
        $rows->readMany($ctx, ['delivery' => ['ru' => 1], $year => ['ru' => 1]]);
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
        $effective = new EffectiveValuesResolver;
        $accepts = static fn (mixed $v): bool => $v === null || (is_int($v) && $v >= 1 && $v <= 24);

        // Step 1: weekly = 6; page A overrides locally to 4; page B inherits 6 -> 4/6
        $weeklyV1 = EffectiveValuesResolver::resolveSectionsForLocale(['weekly' => ['limit' => 6]]);
        $pageA = $effective->resolveField($resolveField, 'core.grid', 'limit', ['limit' => 4], $weeklyV1['weekly']['values'], [], [], $accepts);
        $pageB = $effective->resolveField($resolveField, 'core.grid', 'limit', [], $weeklyV1['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageA['present']);
        self::assertSame(4, $pageA['value']);
        self::assertSame('local', $pageA['source']);
        self::assertTrue($pageB['present']);
        self::assertSame(6, $pageB['value']);
        self::assertSame('shared', $pageB['source']);

        // Step 2: weekly updated to 8; page A stays 4, page B becomes 8 -> 4/8
        $weeklyV2 = EffectiveValuesResolver::resolveSectionsForLocale(['weekly' => ['limit' => 8]]);
        $pageA2 = $effective->resolveField($resolveField, 'core.grid', 'limit', ['limit' => 4], $weeklyV2['weekly']['values'], [], [], $accepts);
        $pageB2 = $effective->resolveField($resolveField, 'core.grid', 'limit', [], $weeklyV2['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageA2['present']);
        self::assertSame(4, $pageA2['value']);
        self::assertSame('local', $pageA2['source']);
        self::assertTrue($pageB2['present']);
        self::assertSame(8, $pageB2['value']);
        self::assertSame('shared', $pageB2['source']);

        // Explicit null override is distinct from reset and stays null (does not fall through to 8)
        $pageANull = $effective->resolveField($resolveField, 'core.grid', 'limit', ['limit' => null], $weeklyV2['weekly']['values'], [], [], $accepts);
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
        $pageA3 = $effective->resolveField($resolveField, 'core.grid', 'limit', $localAfterReset, $weeklyV2['weekly']['values'], [], [], $accepts);
        self::assertTrue($pageA3['present']);
        self::assertSame(8, $pageA3['value']);
        self::assertSame('shared', $pageA3['source']);
        self::assertSame(8, $pageB2['value']);
    }
}
