<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flex\Content\Documents\NodeKind;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Contracts\PublishReleaseObserver;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Events\WarmPublishedPage;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Queries\ResolvePage;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\TestEnvironment;

/**
 * Concurrency & CAS race test (`ReleaseRaceTest`) using two independent PostgreSQL
 * connections competing with the same `base_release_no`, plus stale-epoch worker checks.
 */
final class PublicationRaceTest extends PublicationTestCase
{
    public function test_two_competing_writers_on_same_base_release_no_exactly_one_wins(): void
    {
        $ctx = $this->makeContext();
        $principal = $this->makePrincipal();

        $doc1 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'Base', 'index' => true], 'slots' => ['main' => []]];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $doc1, 'race-d1');
        $rel1 = $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'race-rel-1');
        self::assertSame(1, $rel1->releaseNo);

        // Prepare two distinct revisions competing for base_release_no = 1 -> release_no = 2
        $docA = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'Writer A', 'index' => true], 'slots' => ['main' => []]];
        $rA = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Writer A', $docA, 'race-dA');

        $docB = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'Writer B', 'index' => true], 'slots' => ['main' => []]];
        $rB = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Writer B', $docB, 'race-dB');

        $candA = $this->buildCandidate($ctx, 2, 1, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $rA['revision'], 'document' => $docA, 'kind' => 'page', 'slug' => 'delivery', 'seo' => ['title' => 'Writer A', 'index' => true]]],
        ], operationKey: 'race-writer-a');

        $candB = $this->buildCandidate($ctx, 2, 1, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $rB['revision'], 'document' => $docB, 'kind' => 'page', 'slug' => 'delivery', 'seo' => ['title' => 'Writer B', 'index' => true]]],
        ], operationKey: 'race-writer-b');

        // Open a completely separate PostgreSQL connection (distinct backend PID)
        $capsuleB = new Capsule;
        $capsuleB->addConnection(TestEnvironment::pgConnectionConfig('app'));
        $connB = $capsuleB->getConnection();
        $connB->statement("SET search_path TO {$this->schemaName}");

        $pidRowA = $this->conn()->selectOne('SELECT pg_backend_pid() AS pid');
        $pidRowB = $connB->selectOne('SELECT pg_backend_pid() AS pid');
        $pidA = is_object($pidRowA) && property_exists($pidRowA, 'pid') && is_numeric($pidRowA->pid) ? (int) $pidRowA->pid : 0;
        $pidB = is_object($pidRowB) && property_exists($pidRowB, 'pid') && is_numeric($pidRowB->pid) ? (int) $pidRowB->pid : 0;
        self::assertNotSame($pidA, $pidB);

        try {
            // Writer A commits release_no = 2 first
            $pubA = $this->makePublisher($this->conn());
            $receiptA = $pubA->handle($ctx, $principal, PublishInput::fromCandidate($candA, 'race-writer-a'));
            self::assertSame(2, $receiptA->releaseNo);

            // Writer B attempts to commit with stale base_release_no = 1 -> MUST fail & roll back completely
            $pubB = $this->makePublisher($connB);
            try {
                $pubB->handle($ctx, $principal, PublishInput::fromCandidate($candB, 'race-writer-b'));
                self::fail('Expected losing writer B to fail.');
            } catch (PublicationException|QueryException $e) {
                self::assertTrue(
                    ($e instanceof PublicationException && $e->httpStatus === 409)
                    || ($e instanceof QueryException && $e->getCode() === '23505'),
                );
            }

            // Head must still be release_no = 2 from Writer A; zero rows from Writer B!
            $rows = new ReleaseRows($this->conn());
            self::assertSame(2, $rows->head($ctx)->releaseNo);
            self::assertNull($rows->findReceiptByOperationKey($ctx, 'race-writer-b'));
            self::assertSame(2, $this->conn()->table('pub_releases')->count());
        } finally {
            $connB->disconnect();
        }
    }

    public function test_cas_update_rejects_stale_base_directly_in_sql(): void
    {
        $ctx = $this->makeContext();
        $doc1 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'v1', 'index' => true], 'slots' => ['main' => []]];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'v1', $doc1, 'cas-d1');
        $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'cas-r1');

        $rows = new ReleaseRows($this->conn());
        $cand2 = $this->buildCandidate($ctx, 2, 1, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], operationKey: 'cas-r2');

        // Stale expected head NULL != 1 -> CAS returns false
        self::assertFalse($rows->advance($ctx, new ExpectedHead(null), $cand2->manifest));
        self::assertSame(1, $rows->head($ctx)->releaseNo);
    }

    public function test_warm_worker_skips_stale_epoch_and_stale_release_without_moving_head(): void
    {
        $ctx = $this->makeContext();
        $doc1 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'v1', 'index' => true], 'slots' => ['main' => []]];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'v1', $doc1, 'w-d1');
        $rel1 = $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'w-r1');

        $cache = new LaravelPageCache(new CacheRepository(new ArrayStore(true)));
        $rows = new ReleaseRows($this->conn());
        $pages = new ResolvePage($rows, $this->makeAuthorizer(), $this->makeDocumentRepository(), $this->compiledBlockRegistry(), $cache);
        $worker = new WarmPublishedPage($rows, $pages, $this->makeAuthorizer());

        $staleEpoch = str_repeat('b', 64);
        $staleScope = new DataScope('default', self::TENANT_ID, null, 'default', 1, 'default', $staleEpoch, 'user', self::AUTHOR_ID);
        $staleEvent = new PublicationReleased($ctx->installationId, $ctx->scope->scopeId, null, 1, $rel1->manifestHash);
        $staleRes = $worker->handle($ctx, null, $staleEvent->envelope($staleScope, 'm-stale', 'c-1', new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        self::assertSame('skipped_stale_epoch', $staleRes->status);
        self::assertSame(0, $staleRes->warmedPages);

        // Fresh epoch warms cache
        $freshScope = new DataScope('default', self::TENANT_ID, null, 'default', 1, 'default', $ctx->restoreEpoch, 'user', self::AUTHOR_ID);
        $publisher = ExecutionContext::fromScalarProjection(['channel' => 'cli', 'locale' => 'fr'] + $ctx->toScalarProjection());
        $freshRes = $worker->handle($publisher, null, $staleEvent->envelope($freshScope, 'm-fresh', 'c-2', new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        $view = $pages->handle($ctx, null, new PageRequest('/delivery', representation: 'html'));
        self::assertTrue($view->cacheHit);
        self::assertSame($view->manifestHash, $rel1->manifestHash);
        self::assertFalse($pages->handle($ctx, $this->makePrincipal(), new PageRequest('/delivery', representation: 'html'))->cacheHit);
        self::assertFalse($pages->handle($ctx, null, new PageRequest('/delivery'))->cacheHit);
        self::assertSame('warmed', $freshRes->status);
        self::assertSame(1, $freshRes->warmedPages);
        $this->publishDocs($ctx, 2, 1, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'w-r2');
        $stale = $worker->handle($ctx, null, $staleEvent->envelope($freshScope, 'm-repeat', 'c-3', new \DateTimeImmutable));
        self::assertSame('skipped_stale_release', $stale->status);
        $next = $pages->handle($ctx, null, new PageRequest('/delivery', representation: 'html'));
        self::assertFalse($next->cacheHit);
        self::assertSame(2, $next->releaseNo);
        self::assertNotSame($view->cacheKey, $next->cacheKey);
    }

    public function test_observer_failures_roll_back_full_transaction(): void
    {
        $ctx = $this->makeContext();
        $principal = $this->makePrincipal();

        $doc1 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'v1', 'index' => true], 'slots' => ['main' => []]];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'v1', $doc1, 'obs-d1');
        $this->publishDocs($ctx, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'delivery']],
        ], 'obs-r1');

        $doc2 = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'delivery', 'seo' => ['title' => 'v2', 'index' => true], 'slots' => ['main' => []]];
        $r2 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'v2', $doc2, 'obs-d2');

        foreach (['afterRoutes', 'beforeHeadAdvance', 'afterOutbox'] as $failAt) {
            $opKey = 'obs-fail-'.$failAt;
            $cand = $this->buildCandidate($ctx, 2, 1, [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r2['revision'], 'document' => $doc2, 'kind' => 'page', 'slug' => 'delivery']],
            ], operationKey: $opKey);

            $observer = new readonly class($failAt) implements PublishReleaseObserver
            {
                public function __construct(private string $failAt) {}

                public function afterRoutes(int $releaseNo): void
                {
                    if ($this->failAt === 'afterRoutes') {
                        throw new \RuntimeException('boom afterRoutes');
                    }
                }

                public function beforeHeadAdvance(int $releaseNo): void
                {
                    if ($this->failAt === 'beforeHeadAdvance') {
                        throw new \RuntimeException('boom beforeHeadAdvance');
                    }
                }

                public function afterHeadAdvance(int $releaseNo): void {}

                public function afterOutbox(int $releaseNo): void
                {
                    if ($this->failAt === 'afterOutbox') {
                        throw new \RuntimeException('boom afterOutbox');
                    }
                }
            };

            try {
                $this->makePublisher($this->conn(), $observer)->handle($ctx, $principal, PublishInput::fromCandidate($cand, $opKey));
                self::fail("Expected observer exception at {$failAt}.");
            } catch (\RuntimeException $e) {
                self::assertSame("boom {$failAt}", $e->getMessage());
            }

            $rows = new ReleaseRows($this->conn());
            self::assertSame(1, $rows->head($ctx)->releaseNo, "Head moved despite failure at {$failAt}.");
            self::assertNull($rows->findReceiptByOperationKey($ctx, $opKey), "Receipt persisted despite failure at {$failAt}.");
            self::assertSame(1, $this->conn()->table('pub_releases')->count(), "pub_releases leaked at {$failAt}.");
            self::assertSame(1, $this->conn()->table('pub_routes')->count(), "pub_routes leaked at {$failAt}.");
            self::assertSame(1, $this->conn()->table('sys_audit_log')->count(), "sys_audit_log leaked at {$failAt}.");
        }
    }
}
