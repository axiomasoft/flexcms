<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use Flex\Content\Documents\NodeKind;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\RouteContribution;
use Illuminate\Database\QueryException;

final class RedirectDeferredTriggerTest extends PublicationTestCase
{
    public function test_redirect_without_canonical_raises_sqlstate_23514_missing_canonical(): void
    {
        $ctx = $this->makeContext();
        $conn = $this->conn();

        $conn->beginTransaction();
        try {
            $conn->statement(
                'INSERT INTO pub_releases
                    (installation_id, site_id, release_no, base_release_no, operation_key, input_hash, subject_id, impact_hash, manifest, manifest_hash, event_id, created_at)
                 VALUES (?, ?, 1, NULL, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, clock_timestamp())',
                [
                    $ctx->installationId,
                    $ctx->scope->scopeId,
                    'op-dangling-redirect',
                    str_repeat('1', 64),
                    self::AUTHOR_ID,
                    str_repeat('2', 64),
                    json_encode(['documents' => new \stdClass, 'routes' => [], 'placements' => []], JSON_THROW_ON_ERROR),
                    str_repeat('3', 64),
                    '01950000-0000-7000-8000-000000009001',
                ],
            );

            $conn->statement(
                'INSERT INTO pub_routes
                    (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, false)',
                [
                    $ctx->installationId,
                    $ctx->scope->scopeId,
                    'ru',
                    '/orphan-redirect',
                    'cms.page',
                    self::DOC_DELIVERY,
                    'redirect',
                ],
            );

            $conn->statement('SET CONSTRAINTS ALL IMMEDIATE');
            self::fail('Expected SQLSTATE 23514 missing_canonical from deferred trigger pub_routes_redirect_ck.');
        } catch (QueryException $e) {
            self::assertSame('23514', $e->getCode());
            self::assertStringContainsString('missing_canonical', $e->getMessage());
        } finally {
            $conn->rollBack();
        }

        // Verify full rollback left zero rows.
        self::assertSame(0, $conn->table('pub_releases')->count());
        self::assertSame(0, $conn->table('pub_routes')->count());
    }

    public function test_valid_redirect_and_gone_410_resolve_correctly(): void
    {
        $ctx = $this->makeContext();
        $docArray = [
            'format' => 1,
            'schemaVersion' => 1,
            'slug' => 'delivery',
            'seo' => ['title' => 'Доставка', 'index' => true],
            'slots' => ['main' => []],
        ];
        $rev = $this->createAndSeal($ctx, self::DOC_DELIVERY, 'delivery', NodeKind::Page, 'delivery', 'Доставка', $docArray, 'op-d1');

        $candidate = $this->buildCandidate(
            ctx: $ctx,
            releaseNo: 1,
            baseReleaseNo: null,
            documents: [
                self::DOC_DELIVERY => ['ru' => ['revision' => $rev['revision'], 'document' => $docArray, 'kind' => 'page', 'slug' => 'delivery', 'seo' => ['title' => 'Доставка', 'index' => true]]],
            ],
            routeContributions: [
                new RouteContribution('ru', '/old-delivery', 'cms.content', self::DOC_DELIVERY, kind: 'redirect', indexable: false, redirectToPath: '/delivery'),
            ],
            goneEntries: [
                ['path' => '/removed-page', 'locale' => 'ru', 'owner' => 'cms.content', 'target' => 'removed-1'],
            ],
            operationKey: 'op-r1',
        );

        $receipt = $this->makePublisher()->handle($ctx, $this->makePrincipal(), PublishInput::fromCandidate($candidate, 'op-r1'));
        self::assertSame(1, $receipt->releaseNo);

        $resolver = $this->makeResolver();

        $canon = $resolver->handle($ctx, null, new PageRequest('/delivery', 'shop.test'));
        self::assertSame(200, $canon->status);

        $redir = $resolver->handle($ctx, null, new PageRequest('/old-delivery', 'shop.test'));
        self::assertSame(301, $redir->status);
        self::assertSame('https://shop.test/delivery', $redir->location);

        $gone = $resolver->handle($ctx, null, new PageRequest('/removed-page', 'shop.test'));
        self::assertSame(410, $gone->status);

        $missing = $resolver->handle($ctx, null, new PageRequest('/never-existed', 'shop.test'));
        self::assertSame(404, $missing->status);
    }
}
