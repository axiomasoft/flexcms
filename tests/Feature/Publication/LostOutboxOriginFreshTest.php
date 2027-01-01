<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use Flex\Content\Documents\NodeKind;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Queries\ResolvePage;

final class LostOutboxOriginFreshTest extends PublicationTestCase
{
    public function test_100_origin_reads_return_release_2_even_when_outbox_event_is_lost(): void
    {
        $ctx = $this->makeContext();

        $doc1 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'Версия 1', 'index' => true], 'slots' => ['main' => []]];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $doc1, 'op-1');
        $rel1 = $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'pub-1');
        self::assertSame(1, $rel1->releaseNo);

        // Simulate lost outbox message on release_no = 2
        $doc2 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'Обновление', 'index' => true], 'slots' => ['main' => []]];
        $r2 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $doc2, 'op-2');
        $this->dropOutbox = true;
        $rel2 = $this->publishDocs($ctx, 2, 1, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r2['revision'], 'document' => $doc2, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'pub-2');
        self::assertSame(2, $rel2->releaseNo);
        self::assertCount(1, $this->outboxEnvelopes, 'Expected outbox event for release 2 to be dropped.');

        $resolver = $this->makeResolver();
        for ($i = 0; $i < 100; $i++) {
            $view = $resolver->handle($ctx, null, new PageRequest('/delivery', 'shop.test'));
            self::assertSame(200, $view->status);
            self::assertSame(2, $view->releaseNo, "Origin read #{$i} returned stale release.");
            self::assertSame('Обновление', $view->seo['title']);
        }

        // Rollback to r1 creates NEW release_no = 3 (base_release_no = 2)
        $rel3 = $this->publishDocs($ctx, 3, 2, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'pub-rollback-3', purpose: 'rollback');
        self::assertSame(3, $rel3->releaseNo);
        self::assertSame(2, $rel3->baseReleaseNo);

        $afterRollback = $resolver->handle($ctx, null, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(3, $afterRollback->releaseNo);
        self::assertSame('Версия 1', $afterRollback->seo['title']);
    }

    public function test_head_read_failure_returns_503(): void
    {
        $ctx = $this->makeContext();
        $brokenRepo = new class($this->conn()) extends ReleaseRows
        {
            public function head(object $scope): ReleaseRef
            {
                throw new \PDOException('simulated_head_read_failure');
            }
        };
        $resolver = new ResolvePage($brokenRepo, authorizer: $this->makeAuthorizer());
        $view = $resolver->handle($ctx, null, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(503, $view->status);
        self::assertSame('head_unverified', $view->code);
    }
}
