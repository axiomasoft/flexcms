<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flex\Content\Documents\NodeKind;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\RouteContribution;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Publication\Redirects\RedirectRepository;
use Flex\Publication\Seo\RobotsGenerator;
use Flex\Publication\Seo\SitemapGenerator;
use Tests\Feature\Publication\PublicationTestCase;

final class PublishReleaseTest extends PublicationTestCase
{
    public function test_schema_map_sha256_and_tables_match_clean_slate_ddl(): void
    {
        $root = dirname(__DIR__, 2);
        $spec = json_decode((string) file_get_contents($root.'/packages/publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            ['pub_releases', 'pub_release_heads', 'pub_routes', 'pub_redirects', 'pub_preview_tokens'],
            $spec['migrations'][0]['tables'],
        );
        $migrationFile = $root.'/packages/publication/database/migrations/tenant/'.$spec['migrations'][0]['migration'].'.php';
        self::assertSame($spec['migrations'][0]['sha256'], hash_file('sha256', $migrationFile));

        // Verify all 5 tables exist in PG 17
        foreach ($spec['migrations'][0]['tables'] as $table) {
            self::assertSame(0, $this->conn()->table($table)->count());
        }
    }

    public function test_candidate_is_bound_to_site_owner_session_and_restore_epoch_before_writes(): void
    {
        $scope = $this->makeContext();
        $owner = $this->makePrincipal();
        $publisher = $this->makePublisher();
        $candidate = $this->buildCandidate($scope, 1, null, []);
        $input = PublishInput::fromCandidate($candidate, 'bound');
        $otherSession = new PublishInput('bound', null, [], $input->impactRef, $input->manifestRef, 'another-session');

        foreach ([
            [$this->makeContext(siteId: self::DOC_PROMO), $owner, $input, 'hidden', 404],
            [$this->makeContext(epoch: str_repeat('b', 64)), $owner, $input, 'hidden', 404],
            [$scope, $this->makePrincipal(self::DOC_PROMO), $input, 'candidate_owner_mismatch', 403],
            [$scope, $owner, $otherSession, 'candidate_session_mismatch', 409],
        ] as [$context, $actor, $request, $code, $status]) {
            try {
                $publisher->handle($context, $actor, $request);
                self::fail("Expected {$code}.");
            } catch (PublicationException $error) {
                self::assertSame($code, $error->errorCode);
                self::assertSame($status, $error->httpStatus);
            }
        }

        self::assertSame(0, $this->conn()->table('pub_release_heads')->count());
        self::assertSame(0, $this->conn()->table('pub_releases')->count());
        self::assertSame([], $this->auditEntries);
        self::assertSame([], $this->outboxEnvelopes);
    }

    public function test_candidate_rejects_changes_to_cached_manifest_placements(): void
    {
        $scope = $this->makeContext();
        $candidate = $this->buildCandidate($scope, 1, null, [], placements: [self::FILE_ID]);
        $cached = $candidate->toCacheArray();
        $cached['manifest']['placements'] = [];
        $this->candidateStore?->put(ReleaseCandidate::fromCacheArray($cached));

        try {
            $this->makePublisher()->handle($scope, $this->makePrincipal(), PublishInput::fromCandidate($candidate, 'tampered'));
            self::fail('A cached candidate may not omit its placements.');
        } catch (PublicationException $error) {
            self::assertSame('candidate_input_mismatch', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
        }

        self::assertSame(0, $this->conn()->table('pub_releases')->count());
        self::assertSame([], $this->outboxEnvelopes);
    }

    public function test_reference_only_check_rejects_a_different_prepared_impact_before_writes(): void
    {
        $scope = $this->makeContext();
        $document = ['format' => 1, 'schemaVersion' => 1, 'slug' => 'home', 'slots' => ['main' => []]];
        $this->createAndSeal($scope, self::DOC_DELIVERY, 'home', NodeKind::Page, 'home', 'Home', $document, 'home');
        $candidate = $this->buildCandidate($scope, 1, null, [
            self::DOC_DELIVERY => ['ru' => ['revision' => 1, 'document' => $document, 'slug' => 'home']],
        ]);
        self::assertNull($candidate->manifest->sharedDocumentIds);
        $cached = $candidate->toCacheArray();
        $cached['impact']['impactHash'] = str_repeat('0', 64);
        $this->candidateStore?->put(ReleaseCandidate::fromCacheArray($cached));

        try {
            $this->makePublisher()->handle($scope, $this->makePrincipal(), PublishInput::fromCandidate($candidate, 'diverged'));
            self::fail('A reference-only check must match the impact prepared from the sealed documents.');
        } catch (PublicationException $error) {
            self::assertSame('impact_changed', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
        }

        self::assertSame(0, $this->conn()->table('pub_releases')->count());
        self::assertSame([], $this->outboxEnvelopes);
    }

    public function test_idempotent_replay_rollback_preview_tokens_redirects_and_seo(): void
    {
        $ctx = $this->makeContext();
        $principal = $this->makePrincipal();
        $conn = $this->conn();

        $doc1 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'home',
            'seo' => ['title' => 'Главная', 'index' => true],
            'slots' => ['main' => []],
        ];
        $r1 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'home', NodeKind::Page, 'home', 'Главная', $doc1, 'pg-d1');

        $cand1 = $this->buildCandidate(
            ctx: $ctx,
            releaseNo: 1,
            baseReleaseNo: null,
            documents: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'home', 'seo' => ['title' => 'Главная', 'index' => true]]],
            ],
            operationKey: 'pub-replay-1',
        );
        $publisher = $this->makePublisher();
        $first = $publisher->handle($ctx, $principal, PublishInput::fromCandidate($cand1, 'pub-replay-1'));
        self::assertSame(1, $first->releaseNo);
        self::assertFalse($first->replayed);

        // Permanent receipts outlive the prepared candidate and remain private to the publisher.
        $this->candidateStore?->forget($cand1->candidateId);
        $input = PublishInput::fromCandidate($cand1, 'pub-replay-1');
        try {
            $publisher->handle($ctx, $this->makePrincipal(self::DOC_PROMO), $input);
            self::fail('A different principal cannot replay the receipt.');
        } catch (PublicationException $error) {
            self::assertSame('receipt_owner_mismatch', $error->errorCode);
            self::assertSame(403, $error->httpStatus);
        }
        $replay = $publisher->handle($ctx, $principal, $input);
        self::assertSame([...$first->toArray(), 'replayed' => true], $replay->toArray());
        self::assertSame(1, $conn->table('pub_releases')->count());
        self::assertCount(1, $this->auditEntries);
        self::assertCount(1, $this->outboxEnvelopes);
        self::assertSame($first->eventId, $this->outboxEnvelopes[0]->eventId);

        // Different input with same operationKey throws idempotency_conflict
        $doc2 = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'home',
            'seo' => ['title' => 'Главная 2', 'index' => true],
            'slots' => ['main' => []],
        ];
        $r2 = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'home', NodeKind::Page, 'home', 'Главная 2', $doc2, 'pg-d2');
        $candConflict = $this->buildCandidate(
            ctx: $ctx,
            releaseNo: 2,
            baseReleaseNo: 1,
            documents: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r2['revision'], 'document' => $doc2, 'kind' => 'page', 'slug' => 'home', 'seo' => ['title' => 'Главная 2', 'index' => true]]],
            ],
            operationKey: 'pub-replay-1',
        );
        try {
            $publisher->handle($ctx, $principal, PublishInput::fromCandidate($candConflict, 'pub-replay-1'));
            self::fail('Expected idempotency_conflict.');
        } catch (PublicationException $e) {
            self::assertSame('idempotency_conflict', $e->errorCode);
        }

        // Release 2 with non-indexable secondary page & gone route
        $rel2 = $this->publishDocs(
            ctx: $ctx,
            releaseNo: 2,
            baseReleaseNo: 1,
            documents: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r2['revision'], 'document' => $doc2, 'kind' => 'page', 'slug' => 'home', 'seo' => ['title' => 'Главная 2', 'index' => true]]],
            ],
            operationKey: 'pub-rel-2',
            routeContributions: [
                new RouteContribution('ru', '/secret', 'cms.content', self::DOC_PROMO, kind: 'canonical', indexable: false),
            ],
        );
        self::assertSame(2, $rel2->releaseNo);

        // Sitemap includes canonical indexable only
        $rows = new ReleaseRows($conn);
        $sitemap = (new SitemapGenerator($rows))->generate($ctx);
        self::assertStringContainsString('https://shop.test/', $sitemap);
        self::assertStringNotContainsString('/secret', $sitemap);
        self::assertStringContainsString('Sitemap: https://shop.test/sitemap.xml', (new RobotsGenerator($rows))->generate($ctx));

        // Preview tokens: single-use consume
        $tokenHash = $rows->issuePreviewToken(
            scope: $ctx,
            documentId: self::DOC_DELIVERY,
            locale: 'ru',
            draftVersion: 2,
            issuedBy: self::AUTHOR_ID,
            expiresAt: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+10 minutes'),
        );
        $consumed = $rows->consumePreviewToken($ctx, $tokenHash);
        self::assertNotNull($consumed);
        self::assertSame(self::DOC_DELIVERY, $consumed['document_id']);
        self::assertNull($rows->consumePreviewToken($ctx, $tokenHash), 'Preview token must be single-use.');

        // Manual redirects prevent chains
        $redirects = new RedirectManager(new RedirectRepository($conn));
        $redirects->save($ctx, '/legacy-a', '/target-final', 301);
        try {
            $redirects->save($ctx, '/legacy-b', '/legacy-a', 301);
            self::fail('Expected redirect_chain_forbidden.');
        } catch (PublicationException $e) {
            self::assertSame('redirect_chain_forbidden', $e->errorCode);
        }

        // Rollback to r1 creates release_no = 3
        $rel3 = $this->publishDocs(
            ctx: $ctx,
            releaseNo: 3,
            baseReleaseNo: 2,
            documents: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $r1['revision'], 'document' => $doc1, 'kind' => 'page', 'slug' => 'home', 'seo' => ['title' => 'Главная', 'index' => true]]],
            ],
            operationKey: 'pub-rel-3-rollback',
            purpose: 'rollback',
        );
        self::assertSame(3, $rel3->releaseNo);
        self::assertSame(2, $rel3->baseReleaseNo);
        self::assertSame('Главная', $this->makeResolver()->handle($ctx, null, new PageRequest('/', 'shop.test'))->seo['title']);
    }
}
